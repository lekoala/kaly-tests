<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution\Parallel;

use InvalidArgumentException;
use Kaly\Tests\Definition\Discovery;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Execution\WorkerSession;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Validation\EnvironmentFingerprint;
use Kaly\Tests\Validation\ValidationFingerprinter;
use Throwable;

use function array_key_exists;
use function count;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function fwrite;
use function getmypid;
use function hrtime;
use function is_array;
use function is_file;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function usleep;

use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const STDERR;

/**
 * Entry point for a persistent child worker process (`--worker=DIR`).
 *
 * The worker loads its job manifest once, keeps one WorkerSession alive across
 * all dispatched units, reconstructs only its assigned test files locally and
 * checks that every expected case id from the supervisor still exists.
 *
 * @internal
 */
final class WorkerRunner
{
    public const int PROTOCOL_VERSION = 1;

    private const int POLL_INTERVAL_US = 2_000;

    /**
     * Per-file discovery and planning cache scoped to this worker process.
     *
     * Entries are never evicted so a test file is never required twice inside
     * the same worker, even when loading or planning fails.
     *
     * @var array<string, array{
     *   status: 'loaded'|'failed',
     *   cases: array<string, array{plan: TestPlan, case: CasePlan}>,
     *   planningErrors: array<string, string>,
     *   error: ?string
     * }>
     */
    private array $fileCache = [];

    public function run(string $workerDirectory): int
    {
        $directory = rtrim(str_replace('\\', '/', $workerDirectory), '/');
        $jobPath = $directory . '/job.json';
        $inboxPath = $directory . '/inbox.ndjson';
        $eventsPath = $directory . '/events.ndjson';

        try {
            $job = $this->readJob($jobPath);
            $bootstrap = $job['bootstrap'];

            if ($bootstrap !== null) {
                $this->loadBootstrap($bootstrap);
            }

            $resources = $this->loadResources($job['resources']);
            $pid = getmypid();
            $workerContext = new WorkerContext(
                new RunContext($job['runId'], $job['composition'], $job['workerCount']),
                $job['workerId'],
                $pid === false ? 0 : $pid,
            );
            $session = new WorkerSession($resources, $workerContext);
            $datasetFingerprinter = $job['measureValidationEnvironment']
                ? new ValidationFingerprinter($job['root'], $bootstrap, $job['resources'], 'parallel')
                : null;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'kaly-tests worker startup failed: ' . $exception::class . ': ' . $exception->getMessage() . "\n");

            return 2;
        }

        $environmentProbe = null;
        $validationEnvironment = null;
        $mutableEnvironment = null;
        $environmentError = null;

        if ($job['measureValidationEnvironment']) {
            try {
                $environmentProbe = new EnvironmentFingerprint($job['environmentFingerprint']);
                $validationEnvironment = $environmentProbe->validationValue();
                $mutableEnvironment = $environmentProbe->mutableValidationValue();
            } catch (Throwable $exception) {
                $environmentError = 'Worker environment measurement failed: ' . $exception::class . ': ' . $exception->getMessage();
            }
        }

        NdjsonChannel::append($eventsPath, [
            'v' => self::PROTOCOL_VERSION,
            'type' => 'hello',
            'workerId' => $job['workerId'],
            'pid' => $workerContext->pid,
            'environment' => $validationEnvironment,
            'mutableEnvironment' => $mutableEnvironment,
            'environmentError' => $environmentError,
        ]);

        $inboxOffset = 0;
        $supervisorLock = $job['supervisorLock'];
        $idlePolls = 0;

        try {
            $running = true;

            while ($running) {
                $lines = NdjsonChannel::readLines($inboxPath, $inboxOffset);

                if ($lines === []) {
                    $idlePolls++;

                    if ($supervisorLock !== null && $idlePolls >= 25) {
                        $idlePolls = 0;

                        if ($this->supervisorExited($supervisorLock)) {
                            break;
                        }
                    }

                    usleep(self::POLL_INTERVAL_US);

                    continue;
                }

                $idlePolls = 0;

                foreach ($lines as $line) {
                    $command = json_decode($line, true);

                    if (!is_array($command)) {
                        NdjsonChannel::append($eventsPath, [
                            'v' => self::PROTOCOL_VERSION,
                            'type' => 'runtime:error',
                            'id' => '<worker>',
                            'message' => 'Malformed supervisor command.',
                        ]);

                        continue;
                    }

                    $type = $command['type'] ?? null;

                    if ($type === 'shutdown') {
                        $running = false;

                        break;
                    }

                    if ($type === 'unit') {
                        $this->executeUnit($command, $job['root'], $resources, $session, $eventsPath, $environmentProbe, $datasetFingerprinter);
                    }
                }
            }
        } catch (Throwable $exception) {
            NdjsonChannel::append($eventsPath, [
                'v' => self::PROTOCOL_VERSION,
                'type' => 'runtime:error',
                'id' => '<worker>',
                'message' => 'Worker execution failed: ' . $exception::class . ': ' . $exception->getMessage(),
            ]);
            fwrite(STDERR, 'kaly-tests worker failed: ' . $exception::class . ': ' . $exception->getMessage() . "\n");
        } finally {
            $summary = $session->close();

            foreach ($summary['runtimeErrors'] as $error) {
                NdjsonChannel::append($eventsPath, [
                    'v' => self::PROTOCOL_VERSION,
                    'type' => 'runtime:error',
                    'id' => $error['id'],
                    'message' => $error['message'],
                ]);
            }

            NdjsonChannel::append($eventsPath, [
                'v' => self::PROTOCOL_VERSION,
                'type' => 'worker:done',
                'workerId' => $job['workerId'],
                'workerResources' => $summary['workerResources'],
                'resourceStats' => $summary['resourceStats'],
            ]);
        }

        return 0;
    }

    /**
     * @param array<array-key, mixed> $command
     */
    private function executeUnit(
        array $command,
        string $root,
        ResourceDefinitions $resources,
        WorkerSession $session,
        string $eventsPath,
        ?EnvironmentFingerprint $environmentProbe,
        ?ValidationFingerprinter $datasetFingerprinter,
    ): void {
        $unitId = is_int($command['unitId'] ?? null) ? $command['unitId'] : 0;
        $files = $this->stringList($command['files'] ?? null);
        $expectedIds = $this->stringList($command['expectedIds'] ?? null);
        $startedAt = hrtime(true);

        /**
         * @var list<array{
         *   status: 'loaded'|'failed',
         *   cases: array<string, array{plan: TestPlan, case: CasePlan}>,
         *   planningErrors: array<string, string>,
         *   error: ?string
         * }> $loadedEntries
         */
        $loadedEntries = [];
        $loadError = null;

        foreach ($files as $file) {
            $cached = $this->plansForFile($file, $root, $resources);

            if ($cached['status'] === 'failed') {
                $loadError ??= 'Worker failed to load test file "' . $file . '": ' . ($cached['error'] ?? 'Unknown error.');

                continue;
            }

            $loadedEntries[] = $cached;
        }

        $executedCases = 0;

        if ($loadError !== null) {
            foreach ($expectedIds as $expectedId) {
                $executedCases++;
                $this->emitErrorCaseResult($eventsPath, $unitId, $expectedId, $loadError);
            }
        } else {
            $unitPlans = $this->reconstructPlans($loadedEntries, $expectedIds, $unitId, $eventsPath, $executedCases);
            $casePlans = [];

            foreach ($unitPlans as $unitPlan) {
                foreach ($unitPlan->cases as $unitCase) {
                    $casePlans[$unitCase->id] = $unitCase;
                }
            }

            $environmentBefore = [];
            $session->runPlans(
                $unitPlans,
                static function (string $caseId) use ($eventsPath, $unitId, $environmentProbe, &$environmentBefore): void {
                    if ($environmentProbe !== null) {
                        $environmentBefore[$caseId] = $environmentProbe->mutableValidationValue();
                    }

                    NdjsonChannel::append($eventsPath, [
                        'v' => self::PROTOCOL_VERSION,
                        'type' => 'case:start',
                        'unitId' => $unitId,
                        'id' => $caseId,
                    ]);
                },
                static function (TestResult $result) use ($eventsPath, $unitId, $environmentProbe, $datasetFingerprinter, $casePlans, &$environmentBefore, &$executedCases): void {
                    $executedCases++;
                    NdjsonChannel::append($eventsPath, [
                        'v' => self::PROTOCOL_VERSION,
                        'type' => 'case:result',
                        'unitId' => $unitId,
                        'id' => $result->id,
                        'status' => $result->status->value,
                        'message' => $result->message,
                        'location' => $result->location,
                        'failureKind' => $result->failureKind,
                        'assertions' => $result->assertions,
                        'durationMs' => $result->durationMs,
                        'acquisitionMs' => $result->acquisitionMs,
                        'testMs' => $result->testMs,
                        'cleanupMs' => $result->cleanupMs,
                        'resources' => $result->resources,
                        'datasetHash' => isset($casePlans[$result->id]) && $datasetFingerprinter !== null
                            ? $datasetFingerprinter->datasetFingerprint($casePlans[$result->id])['hash']
                            : null,
                        'environmentBefore' => $environmentBefore[$result->id] ?? null,
                        'environmentAfter' => $environmentProbe?->mutableValidationValue(),
                        'definitionLocation' => $result->definitionLocation,
                        'callbackLocation' => $result->callbackLocation,
                    ]);
                },
            );
        }

        $busyMs = (hrtime(true) - $startedAt) / 1_000_000;

        NdjsonChannel::append($eventsPath, [
            'v' => self::PROTOCOL_VERSION,
            'type' => 'unit:done',
            'unitId' => $unitId,
            'cases' => $executedCases,
            'busyMs' => $busyMs,
        ]);
    }

    /**
     * Discovers and plans a test file at most once per worker process.
     *
     * @return array{
     *   status: 'loaded'|'failed',
     *   cases: array<string, array{plan: TestPlan, case: CasePlan}>,
     *   planningErrors: array<string, string>,
     *   error: ?string
     * }
     */
    private function plansForFile(string $file, string $root, ResourceDefinitions $resources): array
    {
        if (array_key_exists($file, $this->fileCache)) {
            return $this->fileCache[$file];
        }

        try {
            $tests = (new Discovery())->discover([$file], $root, true);
            $planning = (new Planner($resources))->planAll($tests);
        } catch (Throwable $exception) {
            return $this->fileCache[$file] = [
                'status' => 'failed',
                'cases' => [],
                'planningErrors' => [],
                'error' => $exception::class . ': ' . $exception->getMessage(),
            ];
        }

        /** @var array<string, array{plan: TestPlan, case: CasePlan}> $byCaseId */
        $byCaseId = [];

        foreach ($planning->plans as $plan) {
            foreach ($plan->cases as $case) {
                $byCaseId[$case->id] = ['plan' => $plan, 'case' => $case];
            }
        }

        /** @var array<string, string> $planningErrors */
        $planningErrors = [];

        foreach ($planning->errors as $error) {
            $planningErrors[$error['id']] = $error['message'];
        }

        return $this->fileCache[$file] = [
            'status' => 'loaded',
            'cases' => $byCaseId,
            'planningErrors' => $planningErrors,
            'error' => null,
        ];
    }

    /**
     * Keeps only the expected case ids from the cached per-file plans without
     * copying the full file index, preserving the supervisor's order and
     * reporting cached planning errors or missing ids.
     *
     * @param list<array{
     *   status: 'loaded'|'failed',
     *   cases: array<string, array{plan: TestPlan, case: CasePlan}>,
     *   planningErrors: array<string, string>,
     *   error: ?string
     * }> $loadedEntries
     * @param list<string> $expectedIds
     * @return list<TestPlan>
     */
    private function reconstructPlans(
        array $loadedEntries,
        array $expectedIds,
        int $unitId,
        string $eventsPath,
        int &$executedCases,
    ): array {
        $selected = [];

        foreach ($expectedIds as $id) {
            $entry = null;

            foreach ($loadedEntries as $cached) {
                if (isset($cached['cases'][$id])) {
                    $entry = $cached['cases'][$id];
                    break;
                }
            }

            if ($entry === null) {
                $planningError = $this->planningErrorFor($loadedEntries, $id);

                if ($planningError !== null) {
                    $executedCases++;
                    $this->emitErrorCaseResult(
                        $eventsPath,
                        $unitId,
                        $id,
                        'Worker planning error for "' . $id . '": ' . $planningError,
                    );

                    continue;
                }

                NdjsonChannel::append($eventsPath, [
                    'v' => self::PROTOCOL_VERSION,
                    'type' => 'runtime:error',
                    'id' => $id,
                    'message' => 'Worker could not reconstruct planned case: ' . $id,
                ]);

                continue;
            }

            $plan = $entry['plan'];
            $selected[] = new TestPlan(
                $plan->id,
                $plan->file,
                $plan->definition,
                [$entry['case']],
                $plan->skipReason,
            );
        }

        return $selected;
    }

    /**
     * @param list<array{
     *   status: 'loaded'|'failed',
     *   cases: array<string, array{plan: TestPlan, case: CasePlan}>,
     *   planningErrors: array<string, string>,
     *   error: ?string
     * }> $loadedEntries
     */
    private function planningErrorFor(array $loadedEntries, string $caseId): ?string
    {
        foreach ($loadedEntries as $cached) {
            if (isset($cached['planningErrors'][$caseId])) {
                return $cached['planningErrors'][$caseId];
            }

            foreach ($cached['planningErrors'] as $errorId => $message) {
                if (str_starts_with($caseId, $errorId . '::')) {
                    return $message;
                }
            }
        }

        return null;
    }

    private function emitErrorCaseResult(string $eventsPath, int $unitId, string $caseId, string $message): void
    {
        NdjsonChannel::append($eventsPath, [
            'v' => self::PROTOCOL_VERSION,
            'type' => 'case:result',
            'unitId' => $unitId,
            'id' => $caseId,
            'status' => TestStatus::Error->value,
            'message' => $message,
            'location' => null,
            'assertions' => 0,
            'durationMs' => 0.0,
            'acquisitionMs' => 0.0,
            'testMs' => 0.0,
            'cleanupMs' => 0.0,
            'resources' => [],
        ]);
    }

    /**
     * @return array{
     *   runId: string,
     *   composition: string,
     *   workerId: int,
     *   workerCount: int,
     *   root: string,
     *   bootstrap: ?string,
     *   resources: ?string,
     *   supervisorLock: ?string,
     *   environmentFingerprint: ?string,
     *   measureValidationEnvironment: bool
     * }
     */
    private function readJob(string $path): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('Worker job manifest not found: ' . $path);
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new InvalidArgumentException('Cannot read worker job manifest: ' . $path);
        }

        $decoded = json_decode($contents, true);

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid worker job manifest: ' . $path);
        }

        $version = $decoded['v'] ?? null;
        $runId = $decoded['runId'] ?? null;
        $composition = $decoded['composition'] ?? null;
        $workerId = $decoded['workerId'] ?? null;
        $workerCount = $decoded['workerCount'] ?? null;
        $root = $decoded['root'] ?? null;
        $bootstrap = $decoded['bootstrap'] ?? null;
        $resources = $decoded['resources'] ?? null;
        $supervisorLock = $decoded['supervisorLock'] ?? null;
        $environmentFingerprint = $decoded['environmentFingerprint'] ?? null;
        $measureValidationEnvironment = $decoded['measureValidationEnvironment'] ?? false;

        if ($version !== self::PROTOCOL_VERSION
            || !is_string($runId)
            || !is_string($composition)
            || !is_int($workerId)
            || !is_int($workerCount)
            || !is_string($root)
            || ($bootstrap !== null && !is_string($bootstrap))
            || ($resources !== null && !is_string($resources))
            || ($supervisorLock !== null && !is_string($supervisorLock))
            || ($environmentFingerprint !== null && !is_string($environmentFingerprint))
            || !is_bool($measureValidationEnvironment)
        ) {
            throw new InvalidArgumentException('Malformed worker job manifest: ' . $path);
        }

        return [
            'runId' => $runId,
            'composition' => $composition,
            'workerId' => $workerId,
            'workerCount' => $workerCount,
            'root' => $root,
            'bootstrap' => $bootstrap,
            'resources' => $resources,
            'supervisorLock' => $supervisorLock,
            'environmentFingerprint' => $environmentFingerprint,
            'measureValidationEnvironment' => $measureValidationEnvironment,
        ];
    }

    private function supervisorExited(string $lockPath): bool
    {
        if (!is_file($lockPath)) {
            return true;
        }

        $handle = fopen($lockPath, 'rb+');

        if (!is_resource($handle)) {
            return false;
        }

        $acquired = flock($handle, LOCK_EX | LOCK_NB);

        if ($acquired) {
            flock($handle, LOCK_UN);
        }

        fclose($handle);

        return $acquired;
    }

    private function loadBootstrap(string $absolute): void
    {
        if (!is_file($absolute)) {
            throw new InvalidArgumentException('bootstrap file not found: ' . $absolute);
        }

        (static function (string $file): void {
            require $file;
        })($absolute);
    }

    private function loadResources(?string $absolute): ResourceDefinitions
    {
        if ($absolute === null) {
            return ResourceDefinitions::create();
        }

        if (!is_file($absolute)) {
            throw new InvalidArgumentException('Resource file not found: ' . $absolute);
        }

        $resources = (static fn (string $file): mixed => require $file)($absolute);

        if (!$resources instanceof ResourceDefinitions) {
            throw new InvalidArgumentException('Resource file must return ResourceDefinitions: ' . $absolute);
        }

        return $resources;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];

        foreach ($value as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list;
    }
}
