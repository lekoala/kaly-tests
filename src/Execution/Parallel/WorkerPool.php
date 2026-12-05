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
use Throwable;

use function array_key_exists;
use function array_keys;
use function array_shift;
use function array_slice;
use function bin2hex;
use function chmod;
use function count;
use function fclose;
use function flock;
use function fopen;
use function function_exists;
use function hrtime;
use function implode;
use function in_array;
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
 * Units (test definitions, keeping each definition's dataset together) are
 * dispatched dynamically in FIFO order as workers become ready. Results are
 * buffered and re-emitted in deterministic plan order. The supervisor owns
 * expected-id accounting, crash synthesis, inactivity watchdogs and engine
 * temp-directory cleanup.
 *
 * @internal
 */
final class WorkerPool
{
    public const int DEFAULT_WORKER_TIMEOUT = 600;

    private const int POLL_INTERVAL_US = 2_000;

    private const int MAX_UNIT_CASES = 4;

    /** @var (callable(int, string): list<string>)|null */
    private readonly mixed $commandFactory;

    /** @var (callable(string, int): void)|null */
    private readonly mixed $caseStartCallback;

    /** @var (callable(TestResult): void)|null */
    private readonly mixed $caseResultCallback;

    /** @var (callable(string, string, ?int): void)|null */
    private readonly mixed $workerErrorCallback;

    /** @var (callable(list<TestPlan>, array<int, string>): list<TestPlan>)|null */
    private readonly mixed $planPreparer;

    private readonly ?string $environmentFingerprint;

    private readonly bool $measureValidationEnvironment;

    private bool $environmentDrifted = false;

    /**
     * @param (callable(int, string): list<string>)|null $commandFactory
     * @param (callable(list<TestPlan>, array<int, string>): list<TestPlan>)|null $planPreparer
     */
    public function __construct(
        private readonly string $root,
        private readonly string $binaryPath,
        private readonly ?string $bootstrapPath,
        private readonly ?string $resourcesPath,
        private readonly RunContext $runContext,
        private readonly int $workerTimeoutSeconds = self::DEFAULT_WORKER_TIMEOUT,
        ?callable $commandFactory = null,
        ?callable $caseStartCallback = null,
        ?callable $caseResultCallback = null,
        ?callable $workerErrorCallback = null,
        ?string $environmentFingerprint = null,
        ?callable $planPreparer = null,
        bool $measureValidationEnvironment = false,
    ) {
        $this->commandFactory = $commandFactory;
        $this->caseStartCallback = $caseStartCallback;
        $this->caseResultCallback = $caseResultCallback;
        $this->workerErrorCallback = $workerErrorCallback;
        $this->environmentFingerprint = $environmentFingerprint;
        $this->planPreparer = $planPreparer;
        $this->measureValidationEnvironment = $measureValidationEnvironment;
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
        $executionReady = $this->planPreparer === null;
        /** @var list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits */
        $pendingUnits = $executionReady ? $units : [];
        /** @var array<string, TestResult> $resultsById */
        $resultsById = [];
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
                    'environmentFingerprint' => $this->environmentFingerprint,
                    'measureValidationEnvironment' => $this->measureValidationEnvironment,
                ]);
                $slot->start($this->workerCommand($workerId, $slot->directory), $this->root);
                $slots[] = $slot;
            }

            while ($this->hasActiveSlots($slots)) {
                if ($interrupted) {
                    $this->recordRuntimeError($runtimeErrors, '<supervisor>', 'Run interrupted by signal.', null);

                    foreach ($slots as $slot) {
                        if (!$slot->isTerminal()) {
                            $slot->terminate();
                            $slot->status = WorkerSlot::STATUS_ABORTED;
                        }
                    }

                    break;
                }

                $hadActivity = false;

                if (!$executionReady) {
                    foreach ($slots as $candidate) {
                        if ($candidate->isTerminal()) {
                            $this->prepareParallelExecution($slots, $plans, $pendingUnits, $runtimeErrors);
                            $executionReady = true;
                            break;
                        }
                    }
                }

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
                        $runtimeErrors,
                        $slots,
                        $plans,
                        $executionReady,
                    )) {
                        $hadActivity = true;
                    }

                    if (!$slot->isRunning()) {
                        $this->drainSlotEvents(
                            $slot,
                            $pendingUnits,
                            $expectedLookup,
                            $resultsById,
                            $runtimeErrors,
                            $slots,
                            $plans,
                            $executionReady,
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
                            $runtimeErrors,
                            $slots,
                            $plans,
                            $executionReady,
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
                $this->recordRuntimeError(
                    $runtimeErrors,
                    '<supervisor>',
                    sprintf(
                        'All workers terminated with %d pending unit(s) remaining.',
                        count($pendingUnits),
                    ),
                    null,
                );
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
     * @param list<array{id: string, message: string}> $runtimeErrors
     * @param list<WorkerSlot> $slots
     * @param list<TestPlan> $plans
     */
    private function drainSlotEvents(
        WorkerSlot $slot,
        array &$pendingUnits,
        array $expectedLookup,
        array &$resultsById,
        array &$runtimeErrors,
        array $slots,
        array $plans,
        bool &$executionReady,
    ): bool {
        $lines = $slot->pollEvents();

        if ($lines === []) {
            return false;
        }

        foreach ($lines as $line) {
            $event = json_decode($line, true);

            if (!is_array($event)) {
                $this->recordRuntimeError(
                    $runtimeErrors,
                    '<worker-' . $slot->id . '>',
                    'Malformed protocol line from worker #' . $slot->id . ': ' . $line,
                    $slot->id,
                );

                continue;
            }

            $version = $event['v'] ?? null;

            if ($version !== WorkerRunner::PROTOCOL_VERSION) {
                $this->recordRuntimeError(
                    $runtimeErrors,
                    '<worker-' . $slot->id . '>',
                    'Unsupported protocol version from worker #' . $slot->id . '.',
                    $slot->id,
                );

                continue;
            }

            $this->handleEvent(
                $slot,
                $event,
                $pendingUnits,
                $expectedLookup,
                $resultsById,
                $runtimeErrors,
                $slots,
                $plans,
                $executionReady,
            );
        }

        return true;
    }

    /**
     * Verifies worker environments once startup has settled, prepares the
     * execution subset, then releases idle workers. A missing environment is
     * intentionally represented as an empty value so verification falls back
     * to real execution instead of trusting the supervisor.
     *
     * @param list<WorkerSlot> $slots
     * @param list<TestPlan> $plans
     * @param list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function prepareParallelExecution(
        array $slots,
        array $plans,
        array &$pendingUnits,
        array &$runtimeErrors,
    ): void {
        $environments = [];

        foreach ($slots as $candidate) {
            $environments[$candidate->id] = $candidate->environment ?? '';
        }

        try {
            $preparedPlans = $this->planPreparer === null ? $plans : ($this->planPreparer)($plans, $environments);
        } catch (Throwable $exception) {
            $this->recordRuntimeError(
                $runtimeErrors,
                '<supervisor>',
                'Parallel validation preparation failed: ' . $exception::class . ': ' . $exception->getMessage(),
                null,
            );
            $preparedPlans = $plans;
        }

        $pendingUnits = $this->buildUnits($preparedPlans);

        foreach ($slots as $candidate) {
            if (!$candidate->isTerminal() && $candidate->metrics['helloReceived'] && $candidate->currentUnit === null) {
                $this->dispatchNextOrShutdown($candidate, $pendingUnits);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @param list<array{unitId: int, files: list<string>, expectedIds: list<string>}> $pendingUnits
     * @param array<string, true> $expectedLookup
     * @param array<string, TestResult> $resultsById
     * @param list<array{id: string, message: string}> $runtimeErrors
     * @param list<WorkerSlot> $slots
     * @param list<TestPlan> $plans
     */
    private function handleEvent(
        WorkerSlot $slot,
        array $event,
        array &$pendingUnits,
        array $expectedLookup,
        array &$resultsById,
        array &$runtimeErrors,
        array $slots,
        array $plans,
        bool &$executionReady,
    ): void {
        $type = $event['type'] ?? null;

        if ($type === 'hello') {
            if ($slot->metrics['helloReceived']) {
                $this->slotError($slot, $runtimeErrors, 'Duplicate hello from worker #' . $slot->id . '.');

                return;
            }

            if ($slot->metrics['doneReceived']) {
                $this->slotError($slot, $runtimeErrors, 'hello received after worker:done from worker #' . $slot->id . '.');

                return;
            }

            $slot->metrics['helloReceived'] = true;
            $pid = $event['pid'] ?? null;

            if (!is_int($pid) || $pid <= 0) {
                $this->slotError($slot, $runtimeErrors, 'Malformed hello pid from worker #' . $slot->id . '.');
            } else {
                $slot->pid = $pid;
            }

            $workerId = $event['workerId'] ?? null;

            if (!is_int($workerId) || $workerId !== $slot->id) {
                $this->slotError($slot, $runtimeErrors, 'Hello worker id does not match slot #' . $slot->id . '.');
            }

            $environment = $event['environment'] ?? null;
            $mutableEnvironment = $event['mutableEnvironment'] ?? null;
            $environmentError = $event['environmentError'] ?? null;

            if (is_string($environment) && $environment !== '') {
                $slot->environment = $environment;
            }

            if (is_string($mutableEnvironment) && $mutableEnvironment !== '') {
                $slot->mutableEnvironment = $mutableEnvironment;
            }

            if ($this->planPreparer !== null
                && (!is_string($environment) || $environment === '' || !is_string($mutableEnvironment) || $mutableEnvironment === '')
            ) {
                $detail = is_string($environmentError) && $environmentError !== ''
                    ? ' ' . $environmentError
                    : '';
                $this->slotError($slot, $runtimeErrors, 'Missing or malformed worker environment fingerprint.' . $detail);
            }

            if (!$executionReady) {
                foreach ($slots as $candidate) {
                    if (!$candidate->metrics['helloReceived']) {
                        return;
                    }
                }

                $this->prepareParallelExecution($slots, $plans, $pendingUnits, $runtimeErrors);
                $executionReady = true;

                return;
            }

            $this->dispatchNextOrShutdown($slot, $pendingUnits);

            return;
        }

        if ($type === 'case:start') {
            $this->handleCaseStart($slot, $event, $runtimeErrors);

            return;
        }

        if ($type === 'case:result') {
            $this->handleCaseResult($slot, $event, $expectedLookup, $resultsById, $runtimeErrors);

            return;
        }

        if ($type === 'runtime:error') {
            $id = is_string($event['id'] ?? null) ? $event['id'] : '<worker-' . $slot->id . '>';
            $message = is_string($event['message'] ?? null) ? $event['message'] : 'Unknown worker runtime error.';
            $this->recordRuntimeError($runtimeErrors, $id, $message, $slot->id);

            return;
        }

        if ($type === 'unit:done') {
            if ($slot->currentUnit === null) {
                $this->slotError($slot, $runtimeErrors, 'unit:done received without an active unit.');
                $slot->terminate();

                return;
            }

            $unitId = $event['unitId'] ?? null;

            if (!is_int($unitId) || $unitId !== $slot->currentUnit['id']) {
                $this->slotError(
                    $slot,
                    $runtimeErrors,
                    sprintf(
                        'unit:done for unit %s does not match active unit #%d.',
                        is_int($unitId) ? (string) $unitId : '<malformed>',
                        $slot->currentUnit['id'],
                    ),
                );
                $slot->terminate();

                return;
            }

            $busyMs = $event['busyMs'] ?? 0.0;

            if (is_float($busyMs) || is_int($busyMs)) {
                $slot->metrics['busyMs'] += (float) $busyMs;
            }

            $missing = [];

            foreach ($slot->currentUnit['expectedIds'] as $expectedId) {
                if (!isset($slot->currentUnit['received'][$expectedId]) && !isset($resultsById[$expectedId])) {
                    $missing[] = $expectedId;
                }
            }

            if ($missing !== []) {
                $this->slotError(
                    $slot,
                    $runtimeErrors,
                    sprintf(
                        'Unit #%d completed with %d missing case(s): %s',
                        $unitId,
                        count($missing),
                        implode(', ', array_slice($missing, 0, 3)),
                    ),
                );
            }

            $slot->currentUnit = null;
            $this->dispatchNextOrShutdown($slot, $pendingUnits);

            return;
        }

        if ($type === 'worker:done') {
            if (!$slot->metrics['helloReceived']) {
                $this->slotError($slot, $runtimeErrors, 'worker:done received before hello from worker #' . $slot->id . '.');

                return;
            }

            if ($slot->metrics['doneReceived']) {
                $this->slotError($slot, $runtimeErrors, 'Duplicate worker:done from worker #' . $slot->id . '.');

                return;
            }

            if ($slot->currentUnit !== null) {
                $this->slotError(
                    $slot,
                    $runtimeErrors,
                    sprintf(
                        'worker:done received while unit #%d is still active.',
                        $slot->currentUnit['id'],
                    ),
                );
            }

            $slot->metrics['doneReceived'] = true;
            $slot->metrics['workerResources'] = $this->stringList($event['workerResources'] ?? null);
            $slot->metrics['resourceStats'] = $this->parseResourceStats($event['resourceStats'] ?? null);

            return;
        }

        $this->slotError($slot, $runtimeErrors, 'Unknown protocol event from worker #' . $slot->id . '.');
    }

    /**
     * @param array<array-key, mixed> $event
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleCaseStart(
        WorkerSlot $slot,
        array $event,
        array &$runtimeErrors,
    ): void {
        $id = $event['id'] ?? null;

        if (!is_string($id)) {
            $this->slotError($slot, $runtimeErrors, 'Malformed case:start event from worker #' . $slot->id . '.');

            return;
        }

        if ($slot->currentUnit === null) {
            $this->slotError($slot, $runtimeErrors, 'Case start "' . $id . '" received without an active unit.', $id);

            return;
        }

        $unitId = $event['unitId'] ?? null;

        if (!is_int($unitId) || $unitId !== $slot->currentUnit['id']) {
            $this->slotError(
                $slot,
                $runtimeErrors,
                sprintf(
                    'Case start "%s" for unit %s does not match active unit #%d.',
                    $id,
                    is_int($unitId) ? (string) $unitId : '<malformed>',
                    $slot->currentUnit['id'],
                ),
                $id,
            );

            return;
        }

        if (!in_array($id, $slot->currentUnit['expectedIds'], true)) {
            $this->slotError(
                $slot,
                $runtimeErrors,
                'Case start "' . $id . '" is not assigned to active unit #' . $slot->currentUnit['id'] . '.',
                $id,
            );

            return;
        }

        if ($slot->hasCaseStarted($id) || $slot->hasCaseReceived($id)) {
            $this->slotError(
                $slot,
                $runtimeErrors,
                'Duplicate or late case start "' . $id . '" received from worker #' . $slot->id . '.',
                $id,
            );

            return;
        }

        $slot->markCaseStarted($id);
        $this->emitCaseStart($id, $slot->id);
    }

    /**
     * @param array<array-key, mixed> $event
     * @param array<string, true> $expectedLookup
     * @param array<string, TestResult> $resultsById
     * @param list<array{id: string, message: string}> $runtimeErrors
     */
    private function handleCaseResult(
        WorkerSlot $slot,
        array $event,
        array $expectedLookup,
        array &$resultsById,
        array &$runtimeErrors,
    ): void {
        $id = $event['id'] ?? null;
        $statusValue = $event['status'] ?? null;

        if (!is_string($id) || !is_string($statusValue)) {
            $this->slotError($slot, $runtimeErrors, 'Malformed case:result event from worker #' . $slot->id . '.');

            return;
        }

        $status = TestStatus::tryFrom($statusValue);

        if ($status === null) {
            $this->slotError($slot, $runtimeErrors, 'Unknown status "' . $statusValue . '" from worker #' . $slot->id . '.', $id);

            return;
        }

        if (!isset($expectedLookup[$id])) {
            $this->slotError($slot, $runtimeErrors, 'Unexpected case id "' . $id . '" reported by worker #' . $slot->id . '.', $id);

            return;
        }

        if ($slot->currentUnit === null) {
            $this->slotError($slot, $runtimeErrors, 'Case result "' . $id . '" received without an active unit.', $id);

            return;
        }

        $unitId = $event['unitId'] ?? null;

        if (!is_int($unitId) || $unitId !== $slot->currentUnit['id']) {
            $this->slotError(
                $slot,
                $runtimeErrors,
                sprintf(
                    'Case result "%s" for unit %s does not match active unit #%d.',
                    $id,
                    is_int($unitId) ? (string) $unitId : '<malformed>',
                    $slot->currentUnit['id'],
                ),
                $id,
            );

            return;
        }

        if (!in_array($id, $slot->currentUnit['expectedIds'], true)) {
            $this->slotError(
                $slot,
                $runtimeErrors,
                'Case result "' . $id . '" is not assigned to active unit #' . $slot->currentUnit['id'] . '.',
                $id,
            );

            return;
        }

        if (isset($resultsById[$id])) {
            $this->slotError($slot, $runtimeErrors, 'Duplicate case id "' . $id . '" reported by worker #' . $slot->id . '.', $id);

            return;
        }

        $environmentBefore = $event['environmentBefore'] ?? null;
        $environmentAfter = $event['environmentAfter'] ?? null;

        if ($this->measureValidationEnvironment) {
            if (!is_string($environmentBefore) || $environmentBefore === '' || !is_string($environmentAfter) || $environmentAfter === '') {
                $this->slotError($slot, $runtimeErrors, 'Missing mutable environment measurement for case "' . $id . '".', $id);
            } elseif ($environmentBefore !== $environmentAfter) {
                $this->environmentDrifted = true;
                $this->slotError($slot, $runtimeErrors, 'Mutable worker environment changed during case "' . $id . '"; validation evidence is unsafe.', $id);
            } elseif ($slot->mutableEnvironment !== null && $environmentBefore !== $slot->mutableEnvironment) {
                $this->environmentDrifted = true;
                $this->slotError($slot, $runtimeErrors, 'Mutable worker environment drifted before case "' . $id . '"; validation evidence is unsafe.', $id);
            }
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
            definitionLocation: $this->definitionLocation($event['definitionLocation'] ?? null),
            callbackLocation: $this->callbackLocation($event['callbackLocation'] ?? null),
            validationDatasetHash: is_string($event['datasetHash'] ?? null) ? $event['datasetHash'] : null,
            validationEnvironmentBefore: is_string($environmentBefore) ? $environmentBefore : null,
            validationEnvironmentAfter: is_string($environmentAfter) ? $environmentAfter : null,
            failureKind: is_string($event['failureKind'] ?? null) ? $event['failureKind'] : null,
        );

        $slot->metrics['cases']++;
        $slot->markCaseReceived($id);
        $resultsById[$id] = $result;
        $this->emitCaseResult($result);
    }

    /** @param list<array{id: string, message: string}> $runtimeErrors */
    private function slotError(WorkerSlot $slot, array &$runtimeErrors, string $message, ?string $id = null): void
    {
        $this->recordRuntimeError(
            $runtimeErrors,
            $id ?? '<worker-' . $slot->id . '>',
            $message,
            $slot->id,
        );
    }

    /** @param list<array{id: string, message: string}> $runtimeErrors */
    private function recordRuntimeError(array &$runtimeErrors, string $id, string $message, ?int $workerId): void
    {
        $runtimeErrors[] = ['id' => $id, 'message' => $message];

        if ($this->workerErrorCallback !== null) {
            ($this->workerErrorCallback)($id, $message, $workerId);
        }
    }

    public function environmentDrifted(): bool
    {
        return $this->environmentDrifted;
    }

    private function emitCaseStart(string $id, int $workerId): void
    {
        if ($this->caseStartCallback !== null) {
            ($this->caseStartCallback)($id, $workerId);
        }
    }

    private function emitCaseResult(TestResult $result): void
    {
        if ($this->caseResultCallback !== null) {
            ($this->caseResultCallback)($result);
        }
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
            $this->recordRuntimeError(
                $runtimeErrors,
                '<worker-' . $slot->id . '>',
                sprintf(
                    'Worker #%d failed to start for composition "%s" (exit %d)%s',
                    $slot->id,
                    $this->runContext->composition,
                    $exitCode,
                    $stderrSuffix,
                ),
                $slot->id,
            );

            return;
        }

        if ($slot->metrics['doneReceived'] && $exitCode === 0 && $slot->currentUnit === null) {
            $slot->status = WorkerSlot::STATUS_COMPLETED;

            return;
        }

        $slot->status = WorkerSlot::STATUS_CRASHED;
        $detail = match (true) {
            $slot->metrics['doneReceived'] && $slot->currentUnit !== null => sprintf(
                'Worker #%d exited with unit #%d still active after worker:done (exit %d)%s',
                $slot->id,
                $slot->currentUnit['id'],
                $exitCode,
                $stderrSuffix,
            ),
            $slot->metrics['doneReceived'] => sprintf(
                'Worker #%d exited with a non-zero code after worker:done (exit %d)%s',
                $slot->id,
                $exitCode,
                $stderrSuffix,
            ),
            default => sprintf(
                'Worker #%d exited unexpectedly without worker:done (exit %d)%s',
                $slot->id,
                $exitCode,
                $stderrSuffix,
            ),
        };
        $this->recordRuntimeError($runtimeErrors, '<worker-' . $slot->id . '>', $detail, $slot->id);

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
                $this->emitCaseResult($resultsById[$id]);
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
        $this->recordRuntimeError($runtimeErrors, '<worker-' . $slot->id . '>', $detail, $slot->id);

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
                $this->emitCaseResult($resultsById[$id]);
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
     * Groups consecutive test definitions from the same file into dispatch
     * units up to MAX_UNIT_CASES while never splitting a definition (or its
     * dataset) and preserving exact plan order.
     *
     * @param list<TestPlan> $plans
     * @return list<array{unitId: int, files: list<string>, expectedIds: list<string>}>
     */
    private function buildUnits(array $plans): array
    {
        $units = [];
        $unitId = 1;
        $currentFile = null;
        /** @var list<string> $currentIds */
        $currentIds = [];

        foreach ($plans as $plan) {
            $planIds = [];

            foreach ($plan->cases as $case) {
                $planIds[] = $case->id;
            }

            if ($planIds === []) {
                continue;
            }

            $exceedsBatch = $currentIds !== [] && (count($currentIds) + count($planIds)) > self::MAX_UNIT_CASES;

            if ($currentFile !== null && ($currentFile !== $plan->file || $exceedsBatch)) {
                $units[] = [
                    'unitId' => $unitId++,
                    'files' => [$currentFile],
                    'expectedIds' => $currentIds,
                ];
                $currentIds = [];
            }

            $currentFile = $plan->file;

            foreach ($planIds as $id) {
                $currentIds[] = $id;
            }
        }

        if ($currentFile !== null && $currentIds !== []) {
            $units[] = [
                'unitId' => $unitId,
                'files' => [$currentFile],
                'expectedIds' => $currentIds,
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

    /** @return array{file: ?string, line: ?int}|null */
    private function definitionLocation(mixed $value): ?array
    {
        if (!is_array($value) || !array_key_exists('line', $value)) {
            return null;
        }

        return [
            'file' => is_string($value['file'] ?? null) ? $value['file'] : null,
            'line' => is_int($value['line'] ?? null) ? $value['line'] : null,
        ];
    }

    /** @return array{file: ?string, startLine: ?int, endLine: ?int}|null */
    private function callbackLocation(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        return [
            'file' => is_string($value['file'] ?? null) ? $value['file'] : null,
            'startLine' => is_int($value['startLine'] ?? null) ? $value['startLine'] : null,
            'endLine' => is_int($value['endLine'] ?? null) ? $value['endLine'] : null,
        ];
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
