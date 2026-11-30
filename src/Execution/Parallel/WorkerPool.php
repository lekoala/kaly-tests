<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution\Parallel;

use FilesystemIterator;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Resource\RunContext;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_keys;
use function array_shift;
use function bin2hex;
use function chmod;
use function count;
use function fclose;
use function flock;
use function fopen;
use function function_exists;
use function hrtime;
use function ini_get;
use function is_array;
use function is_dir;
use function is_float;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function max;
use function min;
use function mkdir;
use function pcntl_async_signals;
use function pcntl_signal;
use function php_ini_loaded_file;
use function random_bytes;
use function restore_error_handler;
use function rmdir;
use function rtrim;
use function set_error_handler;
use function sort;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;
use function usleep;

use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const SIG_DFL;
use const SIGINT;
use const SIGTERM;

/**
 * Supervises N persistent worker processes over file-based NDJSON channels.
 *
 * Units (grouped by test file) are dispatched dynamically in FIFO order as
 * workers become ready. Results are buffered and re-emitted in deterministic
 * plan order. The supervisor owns expected-id accounting, crash synthesis,
 * inactivity watchdogs and engine temp-directory cleanup.
 *
 * @internal
 */
final class WorkerPool
{
    public const int DEFAULT_WORKER_TIMEOUT = 600;

    private const int POLL_INTERVAL_US = 2_000;

    /** @var (callable(int, string): list<string>)|null */
    private readonly mixed $commandFactory;

    /**
     * @param (callable(int, string): list<string>)|null $commandFactory
     */
    public function __construct(
        private readonly string $root,
        private readonly string $binaryPath,
        private readonly ?string $bootstrapPath,
        private readonly ?string $resourcesPath,
        private readonly RunContext $runContext,
        private readonly int $workerTimeoutSeconds = self::DEFAULT_WORKER_TIMEOUT,
        ?callable $commandFactory = null,
    ) {
        $this->commandFactory = $commandFactory;
    }

    /**
     * @param list<TestPlan> $plans
     * @param list<array{id: string, message: string}> $planningErrors
     */
    public function run(array $plans, array $planningErrors = []): RunResult
    {
        $startedAt = hrtime(true);
        $units = $this->buildUnits($plans);
        $expectedIds = $this->collectExpectedIds($plans);
        /** @var array<string, true> $expectedLookup */
        $expectedLookup = [];

        foreach ($expectedIds as $id) {
            $expectedLookup[$id] = true;
        }

        if ($units === []) {
            return new RunResult(
                [],
                $planningErrors,
                (hrtime(true) - $startedAt) / 1_000_000,
                [],
                [],
                $expectedIds,
                $this->runContext,
                [],
                [],
            );
        }

        $runDir = $this->createRunDirectory();
        $supervisorLockPath = $runDir . '/supervisor.lock';
        $supervisorLock = $this->acquireSupervisorLock($supervisorLockPath);
        $workerCount = min($this->runContext->workerCount, count($units));
        /** @var list<WorkerSlot> $slots */
        $slots = [];
        /** @var list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits */
        $pendingUnits = $units;
        /** @var array<string, TestResult> $resultsById */
        $resultsById = [];
        /** @var list<TestResult> $duplicateResults */
        $duplicateResults = [];
        /** @var list<array{id: string, message: string}> $runtimeErrors */
        $runtimeErrors = [];
        $interrupted = false;

        $signalsRegistered = $this->installSignalHandlers($interrupted);

        try {
            for ($workerId = 1; $workerId <= $workerCount; $workerId++) {
                $slot = new WorkerSlot($workerId, $runDir . '/worker-' . $workerId);
                $slot->prepare([
                    'v' => WorkerRunner::PROTOCOL_VERSION,
                    'runId' => $this->runContext->id,
                    'composition' => $this->runContext->composition,
                    'workerId' => $workerId,
                    'workerCount' => $this->runContext->workerCount,
                    'root' => $this->root,
                    'bootstrap' => $this->bootstrapPath,
                    'resources' => $this->resourcesPath,
                    'supervisorLock' => $supervisorLock !== null ? $supervisorLockPath : null,
                ]);
                $slot->start($this->workerCommand($workerId, $slot->directory), $this->root);
                $slots[] = $slot;
            }

            while ($this->hasActiveSlots($slots)) {
                if ($interrupted) {
                    $runtimeErrors[] = ['id' => '<supervisor>', 'message' => 'Run interrupted by signal.'];

                    foreach ($slots as $slot) {
                        if (!$slot->isTerminal()) {
                            $slot->terminate();
                            $slot->status = WorkerSlot::STATUS_ABORTED;
                        }
                    }

                    break;
                }

                $hadActivity = false;

                foreach ($slots as $slot) {
                    if ($slot->isTerminal()) {
                        continue;
                    }

                    // Always drain pending events before checking exit or timeout.
                    if ($this->drainSlotEvents(
                        $slot,
                        $pendingUnits,
                        $expectedLookup,
                        $resultsById,
                        $duplicateResults,
                        $runtimeErrors,
                    )) {
                        $hadActivity = true;
                    }

                    if (!$slot->isRunning()) {
                        $this->drainSlotEvents(
                            $slot,
                            $pendingUnits,
                            $expectedLookup,
                            $resultsById,
                            $duplicateResults,
                            $runtimeErrors,
                        );
                        $this->handleExitedSlot($slot, $resultsById, $runtimeErrors);
                        $hadActivity = true;

                        continue;
                    }

                    if ($this->isTimedOut($slot)) {
                        // Drain one last time before declaring the worker stalled.
                        if ($this->drainSlotEvents(
                            $slot,
                            $pendingUnits,
                            $expectedLookup,
                            $resultsById,
                            $duplicateResults,
                            $runtimeErrors,
                        )) {
                            $hadActivity = true;

                            continue;
                        }

                        $this->handleTimedOutSlot($slot, $resultsById, $runtimeErrors);
                        $hadActivity = true;
                    }
                }

                if (!$hadActivity && $this->hasActiveSlots($slots)) {
                    usleep(self::POLL_INTERVAL_US);
                }
            }

            if ($pendingUnits !== [] && !$interrupted) {
                $runtimeErrors[] = [
                    'id' => '<supervisor>',
                    'message' => sprintf(
                        'All workers terminated with %d pending unit(s) remaining.',
                        count($pendingUnits),
                    ),
                ];
            }
        } finally {
            foreach ($slots as $slot) {
                $slot->terminate();
            }

            if ($signalsRegistered) {
                $this->restoreSignalHandlers();
            }

            if (is_resource($supervisorLock)) {
                flock($supervisorLock, LOCK_UN);
                fclose($supervisorLock);
            }

            $this->removeDirectory($runDir);
        }

        $orderedResults = [];

        foreach ($expectedIds as $id) {
            if (isset($resultsById[$id])) {
                $orderedResults[] = $resultsById[$id];
            }
        }

        foreach ($duplicateResults as $duplicate) {
            $orderedResults[] = $duplicate;
        }

        $workerResources = [];
        $workerSummaries = [];
        /** @var array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> $resourceStats */
        $resourceStats = [];

        foreach ($slots as $slot) {
            $workerSummaries[] = $slot->summary();

            foreach ($slot->metrics['workerResources'] as $resourceId) {
                $workerResources[$resourceId] = true;
            }

            foreach ($slot->metrics['resourceStats'] as $resourceId => $entry) {
                if (!isset($resourceStats[$resourceId])) {
                    $resourceStats[$resourceId] = $entry;

                    continue;
                }

                $resourceStats[$resourceId]['acquisitions'] += $entry['acquisitions'];
                $resourceStats[$resourceId]['acquisitionMs'] += $entry['acquisitionMs'];
                $resourceStats[$resourceId]['cleanupMs'] += $entry['cleanupMs'];
            }
        }

        $workerResourceList = array_keys($workerResources);
        sort($workerResourceList);

        return new RunResult(
            $orderedResults,
            $planningErrors,
            max(0.0, (hrtime(true) - $startedAt) / 1_000_000),
            $workerResourceList,
            $runtimeErrors,
            $expectedIds,
            $this->runContext,
            $workerSummaries,
            $resourceStats,
        );
    }

    /**
     * @param list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits
     * @param array<string, true> $expectedLookup
     * @param array<string, TestResult> $resultsById
     * @param list<TestResult> $duplicateResults
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function drainSlotEvents(
        WorkerSlot $slot,
        array &$pendingUnits,
        array $expectedLookup,
        array &$resultsById,
        array &$duplicateResults,
        array &$runtimeErrors,
    ): bool {
        $lines = $slot->pollEvents();

        if ($lines === []) {
            return false;
        }

        foreach ($lines as $line) {
            $event = json_decode($line, true);

            if (!is_array($event)) {
                $runtimeErrors[] = [
                    'id' => '<worker-' . $slot->id . '>',
                    'message' => 'Malformed protocol line from worker #' . $slot->id . ': ' . $line,
                ];

                continue;
            }

            $version = $event['v'] ?? null;

            if ($version !== WorkerRunner::PROTOCOL_VERSION) {
                $runtimeErrors[] = [
                    'id' => '<worker-' . $slot->id . '>',
                    'message' => 'Unsupported protocol version from worker #' . $slot->id . '.',
                ];

                continue;
            }

            $this->handleEvent($slot, $event, $pendingUnits, $expectedLookup, $resultsById, $duplicateResults, $runtimeErrors);
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $event
     * @param list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits
     * @param array<string, true> $expectedLookup
     * @param array<string, TestResult> $resultsById
     * @param list<TestResult> $duplicateResults
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleEvent(
        WorkerSlot $slot,
        array $event,
        array &$pendingUnits,
        array $expectedLookup,
        array &$resultsById,
        array &$duplicateResults,
        array &$runtimeErrors,
    ): void {
        $type = $event['type'] ?? null;

        if ($type === 'hello') {
            $slot->metrics['helloReceived'] = true;

            if (is_int($event['pid'] ?? null)) {
                $slot->pid = $event['pid'];
            }

            $this->dispatchNextOrShutdown($slot, $pendingUnits);

            return;
        }

        if ($type === 'case:start') {
            return;
        }

        if ($type === 'case:result') {
            $this->handleCaseResult($slot, $event, $expectedLookup, $resultsById, $duplicateResults, $runtimeErrors);

            return;
        }

        if ($type === 'runtime:error') {
            $id = is_string($event['id'] ?? null) ? $event['id'] : '<worker-' . $slot->id . '>';
            $message = is_string($event['message'] ?? null) ? $event['message'] : 'Unknown worker runtime error.';
            $runtimeErrors[] = ['id' => $id, 'message' => $message];

            return;
        }

        if ($type === 'unit:done') {
            $busyMs = $event['busyMs'] ?? 0.0;

            if (is_float($busyMs) || is_int($busyMs)) {
                $slot->metrics['busyMs'] += (float) $busyMs;
            }

            $slot->currentUnit = null;
            $this->dispatchNextOrShutdown($slot, $pendingUnits);

            return;
        }

        if ($type === 'worker:done') {
            $slot->metrics['doneReceived'] = true;
            $slot->metrics['workerResources'] = $this->stringList($event['workerResources'] ?? null);
            $slot->metrics['resourceStats'] = $this->parseResourceStats($event['resourceStats'] ?? null);

            return;
        }

        $runtimeErrors[] = [
            'id' => '<worker-' . $slot->id . '>',
            'message' => 'Unknown protocol event from worker #' . $slot->id . '.',
        ];
    }

    /**
     * @param array<array-key, mixed> $event
     * @param array<string, true> $expectedLookup
     * @param array<string, TestResult> $resultsById
     * @param list<TestResult> $duplicateResults
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleCaseResult(
        WorkerSlot $slot,
        array $event,
        array $expectedLookup,
        array &$resultsById,
        array &$duplicateResults,
        array &$runtimeErrors,
    ): void {
        $id = $event['id'] ?? null;
        $statusValue = $event['status'] ?? null;

        if (!is_string($id) || !is_string($statusValue)) {
            $runtimeErrors[] = [
                'id' => '<worker-' . $slot->id . '>',
                'message' => 'Malformed case:result event from worker #' . $slot->id . '.',
            ];

            return;
        }

        $status = TestStatus::tryFrom($statusValue);

        if ($status === null) {
            $runtimeErrors[] = [
                'id' => $id,
                'message' => 'Unknown status "' . $statusValue . '" from worker #' . $slot->id . '.',
            ];

            return;
        }

        if (!isset($expectedLookup[$id])) {
            $runtimeErrors[] = [
                'id' => $id,
                'message' => 'Unexpected case id "' . $id . '" reported by worker #' . $slot->id . '.',
            ];

            return;
        }

        $result = new TestResult(
            $id,
            $status,
            is_string($event['message'] ?? null) ? $event['message'] : '',
            is_int($event['assertions'] ?? null) ? $event['assertions'] : 0,
            $this->floatValue($event['durationMs'] ?? 0.0),
            $this->floatValue($event['acquisitionMs'] ?? 0.0),
            $this->floatValue($event['testMs'] ?? 0.0),
            $this->floatValue($event['cleanupMs'] ?? 0.0),
            $this->stringList($event['resources'] ?? null),
            is_string($event['location'] ?? null) ? $event['location'] : null,
            $slot->id,
        );

        $slot->metrics['cases']++;
        if ($slot->currentUnit !== null) {
            $slot->currentUnit['received'][$id] = true;
        }

        if (isset($resultsById[$id])) {
            $runtimeErrors[] = [
                'id' => $id,
                'message' => 'Duplicate case id "' . $id . '" reported by worker #' . $slot->id . '.',
            ];
            $duplicateResults[] = $result;

            return;
        }

        $resultsById[$id] = $result;
    }

    /**
     * @param list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits
     */
    private function dispatchNextOrShutdown(WorkerSlot $slot, array &$pendingUnits): void
    {
        if ($pendingUnits === []) {
            $slot->sendShutdown();

            return;
        }

        $unit = array_shift($pendingUnits);
        $slot->dispatchUnit($unit['unitId'], $unit['files'], $unit['expectedIds']);
    }

    /**
     * @param array<string, TestResult> $resultsById
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleExitedSlot(
        WorkerSlot $slot,
        array &$resultsById,
        array &$runtimeErrors,
    ): void {
        $exitCode = $slot->collectExitCode();
        $stderr = $slot->lastStderrLine();
        $stderrSuffix = $stderr === '' ? '' : ': ' . $stderr;

        if (!$slot->metrics['helloReceived']) {
            $slot->status = WorkerSlot::STATUS_CRASHED;
            $runtimeErrors[] = [
                'id' => '<worker-' . $slot->id . '>',
                'message' => sprintf(
                    'Worker #%d failed to start for composition "%s" (exit %d)%s',
                    $slot->id,
                    $this->runContext->composition,
                    $exitCode,
                    $stderrSuffix,
                ),
            ];

            return;
        }

        if ($slot->metrics['doneReceived'] && $exitCode === 0) {
            $slot->status = WorkerSlot::STATUS_COMPLETED;

            return;
        }

        $slot->status = WorkerSlot::STATUS_CRASHED;
        $detail = sprintf(
            'Worker #%d exited unexpectedly without worker:done (exit %d)%s',
            $slot->id,
            $exitCode,
            $stderrSuffix,
        );
        $runtimeErrors[] = ['id' => '<worker-' . $slot->id . '>', 'message' => $detail];

        foreach ($slot->currentUnit['expectedIds'] ?? [] as $id) {
            if (!isset($slot->currentUnit['received'][$id]) && !isset($resultsById[$id])) {
                $resultsById[$id] = new TestResult(
                    $id,
                    TestStatus::Error,
                    $detail,
                    0,
                    0.0,
                    0.0,
                    0.0,
                    0.0,
                    [],
                    null,
                    $slot->id,
                );
            }
        }
    }

    /**
     * @param array<string, TestResult> $resultsById
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleTimedOutSlot(
        WorkerSlot $slot,
        array &$resultsById,
        array &$runtimeErrors,
    ): void {
        $slot->terminate();
        $slot->status = WorkerSlot::STATUS_TIMED_OUT;
        $stderr = $slot->lastStderrLine();
        $stderrSuffix = $stderr === '' ? '' : ': ' . $stderr;
        $detail = sprintf(
            'Worker #%d timed out after %ds of inactivity%s',
            $slot->id,
            $this->workerTimeoutSeconds,
            $stderrSuffix,
        );
        $runtimeErrors[] = ['id' => '<worker-' . $slot->id . '>', 'message' => $detail];

        foreach ($slot->currentUnit['expectedIds'] ?? [] as $id) {
            if (!isset($slot->currentUnit['received'][$id]) && !isset($resultsById[$id])) {
                $resultsById[$id] = new TestResult(
                    $id,
                    TestStatus::Error,
                    $detail,
                    0,
                    0.0,
                    0.0,
                    0.0,
                    0.0,
                    [],
                    null,
                    $slot->id,
                );
            }
        }
    }

    private function isTimedOut(WorkerSlot $slot): bool
    {
        if ($this->workerTimeoutSeconds <= 0) {
            return false;
        }

        $idleSeconds = (hrtime(true) - $slot->timing['lastActivityNs']) / 1_000_000_000;

        return $idleSeconds >= $this->workerTimeoutSeconds;
    }

    /** @param list<WorkerSlot> $slots */
    private function hasActiveSlots(array $slots): bool
    {
        foreach ($slots as $slot) {
            if (!$slot->isTerminal()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groups plans by test file while preserving exact plan order.
     *
     * @param list<TestPlan> $plans
     * @return list<array{unitId: int, files: list<string>, expectedIds: list<string>}>
     */
    private function buildUnits(array $plans): array
    {
        /** @var array<string, list<string>> $byFile */
        $byFile = [];

        foreach ($plans as $plan) {
            foreach ($plan->cases as $case) {
                $byFile[$plan->file][] = $case->id;
            }
        }

        $units = [];
        $unitId = 1;

        foreach ($byFile as $file => $ids) {
            $units[] = [
                'unitId' => $unitId++,
                'files' => [$file],
                'expectedIds' => $ids,
            ];
        }

        return $units;
    }

    /**
     * @param list<TestPlan> $plans
     * @return list<string>
     */
    private function collectExpectedIds(array $plans): array
    {
        $ids = [];

        foreach ($plans as $plan) {
            foreach ($plan->cases as $case) {
                $ids[] = $case->id;
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function workerCommand(int $workerId, string $workerDirectory): array
    {
        if ($this->commandFactory !== null) {
            $factory = $this->commandFactory;

            return $factory($workerId, $workerDirectory);
        }

        $assertions = (string) ini_get('zend.assertions');
        $iniFile = php_ini_loaded_file();
        $command = [PHP_BINARY];

        if (is_string($iniFile) && $iniFile !== '') {
            $command[] = '-c';
            $command[] = $iniFile;
        } elseif ($iniFile === false) {
            $command[] = '-n';
        }

        $command[] = '-d';
        $command[] = 'zend.assertions=' . $assertions;
        $command[] = $this->binaryPath;
        $command[] = '--worker=' . $workerDirectory;

        return $command;
    }

    /** @return resource|null */
    private function acquireSupervisorLock(string $path): mixed
    {
        $handle = fopen($path, 'cb');

        if (!is_resource($handle)) {
            return null;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private function createRunDirectory(): string
    {
        $base = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');
        $path = $base . '/kaly-tests-' . $this->runContext->id . '-' . bin2hex(random_bytes(4));

        if (!mkdir($path, 0o700, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create parallel run directory: ' . $path);
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            chmod($path, 0o700);
        }

        return $path;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        set_error_handler(static fn (): bool => true);

        try {
            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                $pathname = $item->getPathname();

                if ($item->isDir()) {
                    rmdir($pathname);
                } else {
                    unlink($pathname);
                }
            }

            rmdir($path);
        } finally {
            restore_error_handler();
        }
    }

    private function installSignalHandlers(bool &$interrupted): bool
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return false;
        }

        pcntl_async_signals(true);
        $handler = static function () use (&$interrupted): void {
            $interrupted = true;
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);

        return true;
    }

    private function restoreSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
    }

    private function floatValue(mixed $value): float
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        return 0.0;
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

    /**
     * @return array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}>
     */
    private function parseResourceStats(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $stats = [];

        foreach ($value as $id => $entry) {
            if (!is_string($id) || !is_array($entry)) {
                continue;
            }

            $scope = is_string($entry['scope'] ?? null) ? $entry['scope'] : 'test';
            $acquisitions = is_int($entry['acquisitions'] ?? null) ? $entry['acquisitions'] : 0;
            $stats[$id] = [
                'scope' => $scope,
                'acquisitions' => $acquisitions,
                'acquisitionMs' => $this->floatValue($entry['acquisitionMs'] ?? 0.0),
                'cleanupMs' => $this->floatValue($entry['cleanupMs'] ?? 0.0),
            ];
        }

        return $stats;
    }
}
