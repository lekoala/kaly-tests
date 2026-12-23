<?php

declare(strict_types=1);

namespace Kaly\Tests\Cli;

use InvalidArgumentException;
use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Definition\Discovery;
use Kaly\Tests\Definition\TestFile;
use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Execution\Parallel\WorkerPool;
use Kaly\Tests\Execution\Parallel\WorkerRunner;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\Runner;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\PlanningResult;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Proof\MutationCommand;
use Kaly\Tests\Reporting\EventStream;
use Kaly\Tests\Reporting\JsonPlanReporter;
use Kaly\Tests\Reporting\JsonReporter;
use Kaly\Tests\Reporting\JUnitReporter;
use Kaly\Tests\Reporting\OutputPathGuard;
use Kaly\Tests\Reporting\LiveProgress;
use Kaly\Tests\Reporting\ProgressReporter;
use Kaly\Tests\Reporting\PlanReporter;
use Kaly\Tests\Reporting\TextReporter;
use Kaly\Tests\Reporting\VisibleText;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\Selection\SelectionConfig;
use Kaly\Tests\Selection\SelectionReporter;
use Throwable;

use function array_any;
use function array_diff;
use function array_filter;
use function array_fill_keys;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function explode;
use function function_exists;
use function fwrite;
use function getenv;
use function get_included_files;
use function getmypid;
use function hrtime;
use function implode;
use function is_dir;
use function is_file;
use function json_encode;
use function preg_match;
use function preg_quote;
use function random_bytes;
use function realpath;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sort;
use function sprintf;
use function stream_isatty;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpos;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const STDERR;
use const STDOUT;

/**
 * @phpstan-type CliOptions array{
 *   tests: string,
 *   testsExplicit: bool,
 *   resources: ?string,
 *   resourcesExplicit: bool,
 *   selection: ?string,
 *   selectionExplicit: bool,
 *   bootstrap: ?string,
 *   changed: bool,
 *   changedRef: ?string,
 *   filter: ?string,
 *   without: list<string>,
 *   requires: list<string>,
 *   plan: bool,
 *   json: ?string,
 *   junit: ?string,
 *   workers: int,
 *   workerTimeout: int,
 *   workerDir: ?string,
 *   events: ?string,
 *   progress: bool,
 *   target: ?string,
 *   targetLine: ?int,
 *   id: ?string,
 *   workersExplicit: bool,
 *   workerTimeoutExplicit: bool,
 *   slowest: int,
 *   slowestExplicit: bool,
 *   slowestMs: int,
 *   slowestMsExplicit: bool,
 *   help: bool
 * }
 *
 * @internal CLI implementation, not part of the public engine surface.
 */
final class Application
{
    private readonly string $runId;

    private bool $executionIncomplete = false;

    private bool $shutdownGuardRegistered = false;

    private readonly OutputPathGuard $outputPathGuard;

    public function __construct(private readonly string $root)
    {
        $this->runId = bin2hex(random_bytes(8));
        $this->outputPathGuard = new OutputPathGuard($root);
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            return $this->execute($argv);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'kaly-tests: ' . $exception::class . ': ' . VisibleText::of($exception->getMessage()) . "\n");

            return 2;
        }
    }

    /** @param list<string> $argv */
    private function execute(array $argv): int
    {
        $arguments = array_slice($argv, 1);
        $command = 'run';

        if (($arguments[0] ?? null) === 'mutate') {
            array_shift($arguments);

            return (new MutationCommand(
                $this->root,
                $this->resolveBinaryPath($argv[0] ?? null),
            ))->run($arguments);
        }

        if (($arguments[0] ?? null) === 'run' || ($arguments[0] ?? null) === 'plan') {
            $command = array_shift($arguments);
        }

        if (in_array($arguments[0] ?? null, ['run', 'plan', 'mutate'], true)) {
            throw new InvalidArgumentException('Kaly Tests commands cannot be nested.');
        }

        if ($this->mutationModeRequested($arguments)) {
            throw new InvalidArgumentException('Mutation proof uses the mutate command: kaly-tests mutate FILE:LINE [test selection options].');
        }

        $options = $this->parse($arguments, $command === 'plan');

        // Hidden worker mode: skip supervisor setup and run the worker loop.
        if ($options['workerDir'] !== null) {
            return (new WorkerRunner())->run($options['workerDir']);
        }

        // Help is answered before anything is validated or loaded. A broken
        // project must not prevent the CLI from explaining itself.
        if ($options['help']) {
            fwrite(STDOUT, $this->usage());

            return 0;
        }

        $this->validatePaths($options);

        $options['filter'] = $this->normalizeFilter($options['filter']);

        if ($options['filter'] !== null) {
            $this->validateRegex($options['filter']);
        }

        $includedBeforeComposition = array_fill_keys(get_included_files(), true);

        $bootstrapPath = $options['bootstrap'] === null
            ? null
            : $this->absolute($options['bootstrap']);

        if ($bootstrapPath !== null) {
            $this->loadBootstrap($bootstrapPath);
        }

        $definitionContext = $this->definitionContext($options);
        $resourcesPath = $this->resolveDefinitionFile(
            $options['resources'],
            $definitionContext,
            'resources.php',
        );
        $resources = $this->loadResources($resourcesPath);

        $selectionPath = $this->resolveDefinitionFile(
            $options['selection'],
            $definitionContext,
            'selection.php',
        );
        $selectionConfig = $this->loadSelection($selectionPath);

        // A changed definition file must invalidate the selection even when it
        // was passed explicitly or lives above the test directory. Files loaded
        // while composing the run are environment in the same sense: a helper
        // required by the bootstrap, resource definitions or selection file may
        // affect every test even when its path matches a narrow module map.
        $compositionInputs = array_merge(
            $this->invalidationInputs(
                $bootstrapPath,
                $resourcesPath,
                $selectionPath,
            ),
            $this->compositionIncludeInputs($includedBeforeComposition),
        );
        $selectionConfig = $selectionConfig->invalidateOn(...array_values(array_unique($compositionInputs)));

        // --tests restricts the inventory in every mode. A positional target or
        // exact identity is narrower still: discovery starts at its single file.
        $inventoryDirectories = $options['testsExplicit']
            ? [$options['tests']]
            : $selectionConfig->testDirectories();
        $targetFile = null;

        if ($options['target'] !== null) {
            $targetFile = $this->resolveTargetFile($options['target'], $inventoryDirectories);
        } elseif ($options['id'] !== null && $this->isFileBasedIdentity($options['id'])) {
            // Functional identities are file-prefixed because closures are
            // anonymous: discovery can start at their single file. Symbolic
            // class identities carry no file component, so they resolve
            // against the whole inventory after discovery.
            $targetFile = $this->resolveTargetFile(
                $this->identityFile($options['id']),
                $inventoryDirectories,
            );
        }

        $targeted = $targetFile !== null;
        $selection = null;

        $protectedInputs = [];
        foreach ([
            'the project bootstrap' => $bootstrapPath,
            'the resource definitions' => $resourcesPath,
            'the selection configuration' => $selectionPath,
            'the targeted test file' => $targetFile,
        ] as $label => $inputPath) {
            if ($inputPath !== null) {
                $protectedInputs[$label] = $inputPath;
            }
        }

        // Outputs are opened before discovery executes user definitions. A
        // side-effect-free filesystem inventory is enough to protect exact
        // identities and filtered tests alike. Runs without
        // machine-readable outputs do not pay for or depend on that inventory.
        if ($options['json'] !== null || $options['junit'] !== null || $options['events'] !== null) {
            foreach ($this->outputPathGuard->testInputFiles($inventoryDirectories) as $testInputFile) {
                $protectedInputs['the test input file ' . $this->relativeToRoot($testInputFile)] = $testInputFile;
            }
        }

        foreach ([
            '--json' => $options['json'],
            '--junit' => $options['junit'],
            '--events' => $options['events'],
        ] as $option => $outputPath) {
            if ($outputPath !== null) {
                $this->outputPathGuard->validateNonPhpOutput($outputPath, $option, $protectedInputs);
            }
        }

        $eventStream = null;

        if ($options['events'] !== null) {
            $eventStream = new EventStream($this->absolute($options['events']), $this->runId);
            $eventStream->emit('run:start', [
                'workers' => $options['workers'],
                'plan' => $options['plan'],
            ]);
        }

        // Module conventions, maps and module dependencies still come from the
        // selection file; only the inventory start point is narrowed here.
        $discoveryPaths = $targetFile !== null ? [$targetFile] : $inventoryDirectories;
        $scope = $this->scope($options, $inventoryDirectories, $selectionConfig);
        $selectionMs = 0.0;

        $composition = $this->compositionName($resourcesPath);
        $runContext = new RunContext($this->runId, $composition, $options['workers']);

        if ($options['changed']) {
            $selectionStartedAt = hrtime(true);
            $changes = (new GitChanges())->read($this->root, $options['changedRef']);
            $selector = new ChangedSelector($selectionConfig, $inventoryDirectories);
            $selection = $selector->select($changes, $this->root);

            $selectionMs = (hrtime(true) - $selectionStartedAt) / 1_000_000;

            // Diagnostics stay off stdout, so a test that sends headers is not
            // affected by the selection report printed before execution.
            fwrite(STDERR, (new SelectionReporter())->report($selection));

            if ($selection->isEmpty()) {
                $emptyReason = $selection->changes === [] ? 'no_workspace_changes' : 'no_relevant_changes';
                $eventStream?->emit('selection:complete', [
                    'paths' => 0,
                    'selection' => $scope['selection'],
                    'inventoryRestricted' => $scope['inventoryRestricted'],
                    'filtered' => $scope['filtered'],
                ]);
                $eventStream?->emit('plan:complete', [
                    'definitions' => 0,
                    'cases' => 0,
                    'planningErrors' => 0,
                    'workers' => $options['workers'],
                ]);
                $emptyResult = $this->reportEmpty(
                    $emptyReason,
                    $options['json'],
                    $options['junit'],
                    $this->phases($selectionMs, 0.0, 0.0),
                    $selection,
                    $scope,
                    $runContext,
                    $resources,
                    $options['plan'],
                );

                $eventStream?->emit('run:finish', $this->emptyRunFinishEvent($emptyReason, $emptyResult));

                return $this->exitWithEventReportingStatus($emptyResult->exitCode(), $eventStream);
            }

            $discoveryPaths = $selection->files();
        }

        $eventStream?->emit('selection:complete', [
            'paths' => count($discoveryPaths),
            'selection' => $scope['selection'],
            'inventoryRestricted' => $scope['inventoryRestricted'],
            'filtered' => $scope['filtered'],
        ]);

        $discoveryStartedAt = hrtime(true);
        $tests = (new Discovery())->discover($discoveryPaths, $this->root, true);
        $discoveryMs = (hrtime(true) - $discoveryStartedAt) / 1_000_000;

        $targetLineDefinitionIds = null;

        if ($targetFile !== null && $options['targetLine'] !== null) {
            $targetLineDefinitionIds = [];

            foreach ($this->selectTestsAtLine($tests, $targetFile, $options['targetLine']) as $test) {
                $targetLineDefinitionIds[$test->id] = true;
            }
        }

        if ($options['id'] !== null) {
            $options['id'] = $this->canonicalExactIdentity($tests, $options['id']);
        }

        if ($tests === []) {
            // A selection that promised files but discovers nothing is a
            // configuration failure, not an empty run.
            if ($options['changed'] && $selection !== null && $selection->files !== []) {
                throw new InvalidArgumentException('Selected test files produced no definitions.');
            }

            $emptyResult = $this->reportEmpty(
                'no_tests_found',
                $options['json'],
                $options['junit'],
                $this->phases($selectionMs, $discoveryMs, 0.0),
                $selection,
                $scope,
                $runContext,
                $resources,
                $options['plan'],
            );

            $eventStream?->emit('plan:complete', [
                'definitions' => 0,
                'cases' => 0,
                'planningErrors' => 0,
                'workers' => $options['workers'],
            ]);
            $eventStream?->emit('run:finish', $this->emptyRunFinishEvent('no_tests_found', $emptyResult));

            return $this->exitWithEventReportingStatus($emptyResult->exitCode(), $eventStream);
        }

        $planningStartedAt = hrtime(true);
        $planning = (new Planner($resources))->planAll($tests);
        $planning = $this->hintResourceResolution($planning, $tests);
        $planningMs = (hrtime(true) - $planningStartedAt) / 1_000_000;

        $filterMatched = $options['filter'] !== null && $this->filterMatchesAny($planning->plans, $options['filter']);
        $plans = $this->filter($planning->plans, $options);

        if ($targetLineDefinitionIds !== null) {
            $plans = array_values(array_filter(
                $plans,
                static fn (TestPlan $plan): bool => isset($targetLineDefinitionIds[$plan->id]),
            ));
        }

        if ($options['id'] !== null) {
            $plans = $this->filterExactIdentity($plans, $options['id'], $planning->errors);
        }

        $effectiveErrors = $planning->errors;

        if ($targetLineDefinitionIds !== null) {
            $effectiveErrors = array_values(array_filter(
                $effectiveErrors,
                static fn (array $error): bool => isset($targetLineDefinitionIds[$error['id']]),
            ));
        }

        if ($options['id'] !== null) {
            $id = $options['id'];
            $effectiveErrors = array_values(array_filter(
                $effectiveErrors,
                static fn (array $error): bool => $error['id'] === $id || str_starts_with($id, $error['id'] . '::'),
            ));
        }

        $effective = new PlanningResult($plans, $effectiveErrors);

        $plannedCaseCount = 0;

        foreach ($plans as $plan) {
            $plannedCaseCount += count($plan->cases);
        }

        /** @var array<string, array{declarationKind: 'closure'|'method', class: class-string|null, declaringClass: class-string|null, method: ?string, name: string}> $declarationDefinitionMetadata */
        $declarationDefinitionMetadata = [];
        /** @var array<string, array{declarationKind: 'closure'|'method', class: class-string|null, declaringClass: class-string|null, method: ?string, name: string}> $declarationCaseMetadata */
        $declarationCaseMetadata = [];

        foreach ($plans as $plan) {
            $declaration = $plan->definition->declarationMetadata();
            $declarationDefinitionMetadata[$plan->id] = $declaration;

            foreach ($plan->cases as $case) {
                $declarationCaseMetadata[$case->id] = $declaration;
            }
        }

        $eventStream?->emit('plan:complete', [
            'definitions' => count($plans),
            'cases' => $plannedCaseCount,
            'planningErrors' => count($effectiveErrors),
            'workers' => $options['workers'],
        ]);

        if ($targeted && $plans === [] && $effectiveErrors === []) {
            throw new InvalidArgumentException('The exact target is not executable in the selected resource composition.');
        }

        if ($plans === [] && $effectiveErrors === []) {
            $emptyReason = $planning->plans === [] ? 'no_tests_found' : 'excluded_by_filters';

            if ($emptyReason === 'excluded_by_filters' && $options['filter'] !== null && !$filterMatched) {
                throw new InvalidArgumentException('--filter did not match any test case.');
            }

            $emptyResult = $this->reportEmpty(
                $emptyReason,
                $options['json'],
                $options['junit'],
                $this->phases($selectionMs, $discoveryMs, $planningMs),
                $selection,
                $scope,
                $runContext,
                $resources,
                $options['plan'],
            );

            $eventStream?->emit('run:finish', $this->emptyRunFinishEvent($emptyReason, $emptyResult));

            return $this->exitWithEventReportingStatus($emptyResult->exitCode(), $eventStream);
        }

        if ($options['plan']) {
            fwrite(STDOUT, (new PlanReporter())->report($effective));

            if ($options['json'] !== null) {
                $this->writeJson(
                    $options['json'],
                    (new JsonPlanReporter())->document(
                        $effective,
                        $this->phases($selectionMs, $discoveryMs, $planningMs),
                        $selection,
                        $scope,
                        $runContext,
                        $resources,
                        null,
                        $this->root,
                        $declarationDefinitionMetadata,
                    ),
                    'JSON plan',
                );
            }

            $planExitCode = $effectiveErrors === [] ? 0 : 1;
            $eventStream?->emit('run:finish', [
                'exitCode' => $planExitCode,
                'successful' => $planExitCode === 0,
                'planningErrors' => count($effectiveErrors),
                'runtimeErrors' => 0,
                'counts' => ['passed' => 0, 'failed' => 0, 'error' => 0, 'skipped' => 0, 'risky' => 0],
                'assertions' => 0,
                'missing' => 0,
                'emptyReason' => null,
                'cases' => $plannedCaseCount,
            ]);

            return $this->exitWithEventReportingStatus($planExitCode, $eventStream);
        }

        $expectedIds = [];

        foreach ($plans as $plan) {
            foreach ($plan->cases as $case) {
                $expectedIds[] = $case->id;
            }
        }

        $progress = $options['progress']
            ? new ProgressReporter(count($expectedIds), $options['workers'])
            : null;
        $live = $progress === null && $this->isAnsiTerminal(STDERR) ? new LiveProgress(count($expectedIds)) : null;
        $parallel = $options['workers'] > 1;
        $recordCaseStart = $eventStream === null && $live === null ? null : function (string $id, int $workerId) use ($eventStream, $live, $parallel): void {
            $eventStream?->emit('case:start', [
                'id' => $id,
                'workerId' => $workerId,
            ]);

            if (!$parallel) {
                $live?->draw($id);
            }
        };
        $recordCaseResult = $eventStream === null && $progress === null && $live === null ? null : function (TestResult $case) use ($eventStream, $progress, $live, $parallel): void {
            $eventStream?->emit('case:result', [
                'id' => $case->id,
                'status' => $case->status->value,
                'workerId' => $case->workerId,
                'assertions' => $case->assertions,
                'durationMs' => $case->durationMs,
                'message' => $case->message,
                'location' => $case->location,
                'definitionLocation' => JsonReporter::normalizeLocation($case->definitionLocation, $this->root),
                'callbackLocation' => JsonReporter::normalizeLocation($case->callbackLocation, $this->root),
            ]);
            $progress?->caseResult($case);
            $live?->caseResult($case);

            if ($parallel) {
                $live?->draw();
            }
        };
        $recordWorkerError = $eventStream === null ? null : function (string $id, string $message, ?int $workerId) use ($eventStream): void {
            $eventStream->emit('worker:error', [
                'id' => $id,
                'message' => $message,
                'workerId' => $workerId,
            ]);
        };

        $progress?->start();
        $live?->draw();

        $executionStartedAt = hrtime(true);
        $this->executionIncomplete = true;

        if (!$this->shutdownGuardRegistered) {
            $this->shutdownGuardRegistered = true;
            register_shutdown_function(function () use ($live): void {
                if ($this->executionIncomplete) {
                    $live?->abandon();
                    fwrite(STDERR, "kaly-tests: test execution exited before completion; the run is incomplete.
");
                    exit(1);
                }
            });
        }

        try {
            if ($options['workers'] > 1) {
                $binaryPath = $this->resolveBinaryPath($argv[0] ?? null);
                $pool = new WorkerPool(
                    $this->root,
                    $binaryPath,
                    $bootstrapPath,
                    $resourcesPath,
                    $runContext,
                    $options['workerTimeout'],
                    null,
                    $recordCaseStart,
                    $recordCaseResult,
                    $recordWorkerError,
                );
                $raw = $pool->run($plans, $effectiveErrors);
            } else {
                $pid = getmypid();
                $workerContext = new WorkerContext($runContext, 1, $pid === false ? 0 : $pid);
                $raw = (new Runner($resources, $workerContext))->run(
                    $plans,
                    $recordCaseResult,
                    $recordCaseStart === null ? null : static fn (string $id) => $recordCaseStart($id, 1),
                );

                if ($recordWorkerError !== null) {
                    foreach ($raw->runtimeErrors as $runtimeError) {
                        $recordWorkerError($runtimeError['id'], $runtimeError['message'], 1);
                    }
                }
            }
        } finally {
            $this->executionIncomplete = false;
            $live?->erase();
        }

        $executionMs = (hrtime(true) - $executionStartedAt) / 1_000_000;
        $executedResults = $raw->results;
        $runtimeErrors = $raw->runtimeErrors;

        $result = new RunResult(
            $executedResults,
            $effectiveErrors,
            $raw->durationMs,
            $raw->workerResources,
            $runtimeErrors,
            $expectedIds,
            $runContext,
            $raw->workers,
            $raw->resourceStats,
        );

        $progress?->finish(count($result->missingIds()));

        $phases = [
            'selectionMs' => $selectionMs,
            'discoveryMs' => $discoveryMs,
            'planningMs' => $planningMs,
            'executionMs' => $executionMs,
            'acquisitionMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->acquisitionMs),
            'testMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->testMs),
            'cleanupMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->cleanupMs),
        ];

        $reporter = new TextReporter(color: $this->stdoutSupportsColor());
        fwrite(STDOUT, $reporter->report(
            $result,
            $options['slowest'],
            $options['slowestMs'],
            $phases,
            $this->partialScope($options, $scope, $selection),
        ));

        if ($options['json'] !== null) {
            $this->writeJson(
                $options['json'],
                (new JsonReporter())->document($result, $phases, $selection, $scope, null, $this->root, $declarationCaseMetadata),
            );
        }

        if ($options['junit'] !== null) {
            $this->writeFile(
                $options['junit'],
                (new JUnitReporter())->report($result),
                'JUnit XML report',
            );
        }

        $exitCode = $result->exitCode();
        $counts = $result->counts();
        $eventStream?->emit('run:finish', [
            'exitCode' => $exitCode,
            'successful' => $result->isSuccessful(),
            'counts' => $counts,
            'assertions' => $result->assertions(),
            'missing' => count($result->missingIds()),
            'planningErrors' => count($effectiveErrors),
            'runtimeErrors' => count($result->runtimeErrors),
            'emptyReason' => null,
            'cases' => count($expectedIds),
        ]);

        return $this->exitWithEventReportingStatus($exitCode, $eventStream);
    }

    /** @param list<string> $arguments */
    private function mutationModeRequested(array $arguments): bool
    {
        return array_any(
            $arguments,
            static fn (string $argument): bool => $argument === '--mutate' || str_starts_with($argument, '--mutate='),
        );
    }

    /**
     * @param list<string> $arguments
     * @return array{
     *   tests: string,
     *   testsExplicit: bool,
     *   resources: ?string,
     *   resourcesExplicit: bool,
     *   selection: ?string,
     *   selectionExplicit: bool,
     *   bootstrap: ?string,
     *   changed: bool,
     *   changedRef: ?string,
     *   filter: ?string,
     *   without: list<string>,
     *   requires: list<string>,
     *   plan: bool,
     *   json: ?string,
     *   junit: ?string,
     *   workers: int,
     *   workerTimeout: int,
     *   workerDir: ?string,
     *   events: ?string,
     *   progress: bool,
     *   target: ?string,
     *   targetLine: ?int,
     *   id: ?string,
     *   workersExplicit: bool,
     *   workerTimeoutExplicit: bool,
     *   slowest: int,
     *   slowestExplicit: bool,
     *   slowestMs: int,
     *   slowestMsExplicit: bool,
     *   help: bool
     * }
     */
    private function parse(array $arguments, bool $planMode = false): array
    {
        $options = [
            'tests' => 'tests',
            'testsExplicit' => false,
            'resources' => null,
            'resourcesExplicit' => false,
            'selection' => null,
            'selectionExplicit' => false,
            'bootstrap' => null,
            'changed' => false,
            'changedRef' => null,
            'filter' => null,
            'without' => [],
            'requires' => [],
            'plan' => $planMode,
            'json' => null,
            'junit' => null,
            'workers' => 1,
            'workerTimeout' => WorkerPool::DEFAULT_WORKER_TIMEOUT,
            'workerDir' => null,
            'events' => null,
            'progress' => false,
            'target' => null,
            'targetLine' => null,
            'id' => null,
            'workersExplicit' => false,
            'workerTimeoutExplicit' => false,
            'slowest' => 5,
            'slowestExplicit' => false,
            'slowestMs' => TextReporter::DEFAULT_SLOWEST_MS,
            'slowestMsExplicit' => false,
            'help' => false,
        ];

        foreach ($arguments as $argument) {
            if ($argument === '--changed') {
                $options['changed'] = true;
                $options['changedRef'] = null;
                continue;
            }

            if (str_starts_with($argument, '--changed=')) {
                $options['changed'] = true;
                $options['changedRef'] = substr($argument, 10);
                continue;
            }

            if ($argument === '--help' || $argument === '-h') {
                $options['help'] = true;
                continue;
            }

            if (str_starts_with($argument, '--tests=')) {
                $tests = trim(substr($argument, 8));

                if ($tests === '') {
                    throw new InvalidArgumentException('--tests requires a non-empty directory.');
                }

                $options['tests'] = $tests;
                $options['testsExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--resources=')) {
                $options['resources'] = $this->pathValue($argument, 12, '--resources');
                $options['resourcesExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--selection=')) {
                $options['selection'] = $this->pathValue($argument, 12, '--selection');
                $options['selectionExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--bootstrap=')) {
                $options['bootstrap'] = $this->pathValue($argument, 12, '--bootstrap');
                continue;
            }

            if (str_starts_with($argument, '--id=')) {
                $id = substr($argument, 5);

                if (trim($id) === '') {
                    throw new InvalidArgumentException('--id requires a non-empty exact test or case identity.');
                }

                $options['id'] = $id;
                continue;
            }

            if (str_starts_with($argument, '--filter=')) {
                $options['filter'] = substr($argument, 9);
                continue;
            }

            if (str_starts_with($argument, '--without=')) {
                $options['without'] = array_values(array_unique(array_merge(
                    $options['without'],
                    $this->tags(substr($argument, 10)),
                )));
                continue;
            }

            if (str_starts_with($argument, '--requires=')) {
                $options['requires'] = array_values(array_unique(array_merge(
                    $options['requires'],
                    $this->tags(substr($argument, 11)),
                )));
                continue;
            }

            if (str_starts_with($argument, '--json=')) {
                $options['json'] = $this->pathValue($argument, 7, '--json');
                continue;
            }

            if (str_starts_with($argument, '--junit=')) {
                $options['junit'] = $this->pathValue($argument, 8, '--junit');
                continue;
            }

            if (str_starts_with($argument, '--events=')) {
                $options['events'] = $this->pathValue($argument, 9, '--events');
                continue;
            }

            if ($argument === '--progress') {
                $options['progress'] = true;
                continue;
            }

            if (str_starts_with($argument, '--slowest=')) {
                $options['slowest'] = $this->intValue($argument, 10, '--slowest', 0);
                $options['slowestExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--slowest-ms=')) {
                $options['slowestMs'] = $this->intValue($argument, 13, '--slowest-ms', 0);
                $options['slowestMsExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--workers=')) {
                $options['workers'] = $this->intValue($argument, 10, '--workers', 1);
                $options['workersExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--worker-timeout=')) {
                $options['workerTimeout'] = $this->intValue($argument, 17, '--worker-timeout', 0);
                $options['workerTimeoutExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--worker=')) {
                $options['workerDir'] = $this->pathValue($argument, 9, '--worker');
                continue;
            }

            if (!str_starts_with($argument, '-')) {
                if ($options['target'] !== null) {
                    throw new InvalidArgumentException('Only one positional test file target is supported.');
                }

                [$target, $line] = $this->parsePositionalTarget($argument);
                $options['target'] = $target;
                $options['targetLine'] = $line;
                continue;
            }

            throw new InvalidArgumentException('Unknown option: ' . $argument);
        }

        $targeted = $options['target'] !== null || $options['id'] !== null;

        if ($options['target'] !== null && $options['id'] !== null) {
            throw new InvalidArgumentException('A positional test target cannot be combined with --id.');
        }

        if ($targeted && $options['changed']) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --changed.');
        }

        if ($targeted && $options['filter'] !== null) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --filter.');
        }

        if ($options['filter'] !== null && $options['changed']) {
            throw new InvalidArgumentException('--filter is a standalone scope and cannot be combined with --changed.');
        }

        if ($options['plan']) {
            $planOnlyOptions = [];

            foreach ([
                '--junit' => $options['junit'] !== null,
                '--events' => $options['events'] !== null,
                '--progress' => $options['progress'],
                '--workers' => $options['workersExplicit'],
                '--worker-timeout' => $options['workerTimeoutExplicit'],
                '--worker' => $options['workerDir'] !== null,
                '--slowest' => $options['slowestExplicit'],
                '--slowest-ms' => $options['slowestMsExplicit'],
            ] as $option => $used) {
                if ($used) {
                    $planOnlyOptions[] = $option;
                }
            }

            if ($planOnlyOptions !== []) {
                throw new InvalidArgumentException('Plan inspection cannot use execution-only options: ' . implode(', ', $planOnlyOptions) . '.');
            }
        }

        $reportOutputs = [
            '--json' => $options['json'],
            '--junit' => $options['junit'],
            '--events' => $options['events'],
        ];
        $seenOutputs = [];

        foreach ($reportOutputs as $option => $path) {
            if ($path === null) {
                continue;
            }

            $absolute = $this->absolute($path);

            foreach ($seenOutputs as $seenPath => $seenOption) {
                if (!$this->samePath($absolute, $seenPath)) {
                    continue;
                }

                throw new InvalidArgumentException(sprintf(
                    '%s and %s cannot write to the same file: %s',
                    $seenOption,
                    $option,
                    $path,
                ));
            }

            $seenOutputs[$absolute] = $option;
        }

        foreach ($reportOutputs as $option => $path) {
            if ($path !== null) {
                $this->outputPathGuard->validate($path, $option);
            }
        }

        return $options;
    }

    /** @return array{string, ?int} */
    private function parsePositionalTarget(string $argument): array
    {
        $target = str_replace('\\', '/', $argument);
        $line = null;
        $matches = [];

        if (preg_match('/^(.*):(\d+)$/', $target, $matches) === 1) {
            $target = $matches[1];
            $line = (int) $matches[2];

            if ($line < 1) {
                throw new InvalidArgumentException('A positional target line must be a positive integer.');
            }
        }

        if (trim($target) === '') {
            throw new InvalidArgumentException('A positional test target requires a non-empty file path.');
        }

        return [$target, $line];
    }

    private function pathValue(string $argument, int $prefixLength, string $option): string
    {
        $value = trim(substr($argument, $prefixLength));

        if ($value === '') {
            throw new InvalidArgumentException($option . ' requires a non-empty path.');
        }

        return $value;
    }

    private function intValue(string $argument, int $prefixLength, string $option, int $min): int
    {
        $raw = trim(substr($argument, $prefixLength));

        if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
            throw new InvalidArgumentException($option . ' requires an integer >= ' . $min . '.');
        }

        $value = (int) $raw;

        if ($value < $min) {
            throw new InvalidArgumentException($option . ' requires an integer >= ' . $min . '.');
        }

        return $value;
    }

    /** @return list<string> */
    private function tags(string $value): array
    {
        $tags = [];

        foreach (explode(',', strtolower($value)) as $tag) {
            $tag = trim($tag);

            if ($tag !== '') {
                $tags[$tag] = true;
            }
        }

        return array_keys($tags);
    }

    /**
     * Rejects explicit paths that cannot be used before anything is loaded.
     *
     * Help is handled before this method, so an unusable project still gets
     * its usage text.
     *
     * @param CliOptions $options
     */
    private function validatePaths(array $options): void
    {
        if ($options['testsExplicit']) {
            $tests = $this->absolute($options['tests']);

            if (!is_dir($tests)) {
                throw new InvalidArgumentException('Test directory not found: ' . $tests);
            }
        }

        if ($options['bootstrap'] !== null) {
            $bootstrap = $this->absolute($options['bootstrap']);

            if (!is_file($bootstrap)) {
                throw new InvalidArgumentException('bootstrap file not found: ' . $bootstrap);
            }
        }
    }

    /**
     * The directory whose upward lookup defines the resource and selection
     * composition for this invocation.
     *
     * @param CliOptions $options
     */
    private function definitionContext(array $options): string
    {
        if ($options['testsExplicit']) {
            return $options['tests'];
        }

        if ($options['target'] !== null) {
            return dirname(TestSource::canonicalPath($this->absolute($options['target'])));
        }

        if ($options['id'] !== null) {
            $identityFile = $this->identityFile($options['id']);

            if (!$this->isFileBasedIdentity($options['id'])) {
                // Symbolic class identities have no file component. Their composition
                // starts at the conventional or explicit test root, exactly like a full run.
                return $options['tests'];
            }

            return dirname(TestSource::canonicalPath($this->absolute($identityFile)));
        }

        return $options['tests'];
    }

    private function isFileBasedIdentity(string $id): bool
    {
        $separator = strpos($id, '::');

        if ($separator === false) {
            return false;
        }

        return str_ends_with(strtolower(substr($id, 0, $separator)), '.php');
    }

    private function identityFile(string $id): string
    {
        $separator = strpos($id, '::');

        if ($separator === false || $separator === 0) {
            throw new InvalidArgumentException(
                '--id requires an exact identity: FILE::NAME for functional tests, CLASS::METHOD for class-based tests, optionally followed by "::" and a case name.',
            );
        }

        return substr($id, 0, $separator);
    }

    /**
     * Resolves a positional file or the file portion of an exact identity to
     * one canonical inventory file without widening discovery.
     *
     * @param list<string> $inventoryDirectories
     */
    private function resolveTargetFile(string $path, array $inventoryDirectories): string
    {
        $absolute = TestSource::canonicalPath($this->absolute($path));

        if (!TestFile::isTest($absolute)) {
            throw new InvalidArgumentException('Targeted test path is not a .test.php or *Test.php file: ' . $path);
        }

        if (!is_file($absolute)) {
            throw new InvalidArgumentException('Targeted test file not found: ' . $path);
        }

        $real = realpath($absolute);
        $realFile = $this->normalizePath($real === false ? $absolute : $real);
        $insideInventory = false;

        foreach ($inventoryDirectories as $inventoryDirectory) {
            $inventoryAbsolute = TestSource::canonicalPath($this->absolute($inventoryDirectory));
            $inventoryReal = realpath($inventoryAbsolute);
            $boundary = rtrim($this->normalizePath($inventoryReal === false ? $inventoryAbsolute : $inventoryReal), '/');
            $fileCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($realFile) : $realFile;
            $boundaryCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($boundary) : $boundary;

            if (str_starts_with($fileCompare, $boundaryCompare . '/')) {
                $insideInventory = true;
                break;
            }
        }

        if (!$insideInventory) {
            throw new InvalidArgumentException(
                'Targeted test file is outside the configured test inventory: ' . $path,
            );
        }

        return $this->relativeToRoot($absolute);
    }

    /**
     * Selects the single definition whose declaration line or inline callback
     * range contains the requested source line.
     *
     * @param list<DiscoveredTest> $tests
     * @return list<DiscoveredTest>
     */
    private function selectTestsAtLine(array $tests, string $file, int $line): array
    {
        $matches = [];

        foreach ($tests as $test) {
            $source = TestSource::fromDefinition($test->definition, $this->root);
            $declarationMatch = $this->sameLogicalPath($source->declarationFile, $file)
                && $source->declarationLine === $line;
            $callbackMatch = $this->sameLogicalPath($source->callbackFile, $file)
                && $source->callbackStartLine !== null
                && $source->callbackEndLine !== null
                && $source->callbackStartLine <= $line
                && $line <= $source->callbackEndLine;

            if ($declarationMatch || $callbackMatch) {
                $matches[] = $test;
            }
        }

        if ($matches === []) {
            throw new InvalidArgumentException(sprintf(
                'No test definition is declared at %s:%d.',
                $file,
                $line,
            ));
        }

        if (count($matches) > 1) {
            $ids = array_map(static fn (DiscoveredTest $test): string => $test->id, $matches);

            throw new InvalidArgumentException(sprintf(
                'Ambiguous source location %s:%d matches multiple test definitions: %s.',
                $file,
                $line,
                implode(', ', $ids),
            ));
        }

        return $matches;
    }

    private function sameLogicalPath(?string $left, ?string $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        $left = $this->resolvedPathForComparison($left);
        $right = $this->resolvedPathForComparison($right);

        return PHP_OS_FAMILY === 'Windows'
            ? strtolower($left) === strtolower($right)
            : $left === $right;
    }

    private function resolvedPathForComparison(string $path): string
    {
        $absolute = TestSource::canonicalPath($this->absolute($path));
        $real = realpath($absolute);

        return TestSource::canonicalPath($this->normalizePath($real === false ? $absolute : $real));
    }

    /**
     * Resolves an exact identity structurally and detects identities that two
     * definitions can produce before planning removes one side of a final
     * case-id collision.
     *
     * @param list<DiscoveredTest> $tests
     */
    private function canonicalExactIdentity(array $tests, string $id): string
    {
        // Windows users type file paths with backslashes in file-prefixed
        // functional identities. Symbolic class identities are never
        // normalized: backslashes are their namespace separators.
        $pathId = $id;

        if (PHP_OS_FAMILY === 'Windows') {
            $separator = strpos($id, '::');
            $pathId = $separator === false
                ? $this->normalizePath($id)
                : $this->normalizePath(substr($id, 0, $separator)) . substr($id, $separator);
        }

        /** @var list<array{producer: string, canonical: string}> $matches */
        $matches = [];

        foreach ($tests as $test) {
            $input = $test->definition->canonicalIdentity() !== null ? $id : $pathId;
            $bases = [$test->id => $test->id];

            /** @var array<string, array{producer: string, canonical: string}> $produced */
            $produced = [];

            foreach ($bases as $base => $canonicalBase) {
                if ($input === $base) {
                    $produced[$canonicalBase] = ['producer' => $base, 'canonical' => $canonicalBase];
                    continue;
                }

                if (!str_starts_with($input, $base . '::')) {
                    continue;
                }

                foreach ($test->definition->cases as $index => $case) {
                    $suffix = $case['name'] ?? '#' . ((int) $index + 1);
                    $caseId = $base . '::' . $suffix;

                    if ($caseId === $input) {
                        $canonical = $canonicalBase . '::' . $suffix;
                        $produced[$canonical] = ['producer' => $caseId, 'canonical' => $canonical];
                        break;
                    }
                }
            }

            foreach ($produced as $match) {
                $matches[] = $match;
            }
        }

        if ($matches === []) {
            throw new InvalidArgumentException('Unknown exact test or case identity: ' . $id);
        }

        if (count($matches) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Ambiguous exact identity "%s" matches multiple definitions or cases: %s.',
                $id,
                implode(', ', array_map(static fn (array $match): string => $match['producer'], $matches)),
            ));
        }

        $canonical = $matches[0]['canonical'];
        $canonicalProducers = [];

        foreach ($tests as $test) {
            $producesCanonical = $test->id === $canonical;

            if (!$producesCanonical) {
                foreach ($test->definition->cases as $index => $case) {
                    $suffix = $case['name'] ?? '#' . ((int) $index + 1);

                    if ($test->id . '::' . $suffix === $canonical) {
                        $producesCanonical = true;
                        break;
                    }
                }
            }

            if ($producesCanonical) {
                $canonicalProducers[$test->id] = true;
            }
        }

        if (count($canonicalProducers) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Ambiguous exact identity "%s" matches multiple definitions or cases: %s.',
                $id,
                implode(', ', array_keys($canonicalProducers)),
            ));
        }

        return $canonical;
    }

    /**
     * Keeps exactly one definition or one dataset case selected by --id.
     *
     * @param list<TestPlan> $plans
     * @param list<array{id: string, message: string}> $planningErrors
     * @return list<TestPlan>
     */
    private function filterExactIdentity(array $plans, string $id, array $planningErrors): array
    {
        /** @var list<array{plan: TestPlan, case: ?\Kaly\Tests\Planning\CasePlan}> $matches */
        $matches = [];

        foreach ($plans as $plan) {
            if ($plan->id === $id) {
                $matches[] = ['plan' => $plan, 'case' => null];
                continue;
            }

            foreach ($plan->cases as $case) {
                if ($case->id === $id) {
                    $matches[] = ['plan' => $plan, 'case' => $case];
                }
            }
        }

        if ($matches === []) {
            foreach ($planningErrors as $error) {
                if ($error['id'] === $id || str_starts_with($id, $error['id'] . '::')) {
                    return [];
                }
            }

            throw new InvalidArgumentException('Unknown exact test or case identity: ' . $id);
        }

        if (count($matches) > 1) {
            $descriptions = array_map(
                static fn (array $match): string => $match['case']?->id ?? $match['plan']->id,
                $matches,
            );

            throw new InvalidArgumentException(sprintf(
                'Ambiguous exact identity "%s" matches multiple definitions or cases: %s.',
                $id,
                implode(', ', $descriptions),
            ));
        }

        $match = $matches[0];

        if ($match['case'] === null) {
            return [$match['plan']];
        }

        return [new TestPlan(
            $match['plan']->id,
            $match['plan']->file,
            $match['plan']->definition,
            [$match['case']],
            $match['plan']->skipReason,
        )];
    }

    /**
     * Resolves an explicit definition file or the nearest conventional one.
     *
     * A test subdirectory inherits the project definitions: --tests=tests/Booking
     * still uses tests/resources.php and tests/selection.php. The walk stops at
     * the project root, and an absolute path outside the project is only
     * examined where it points.
     */
    private function resolveDefinitionFile(?string $path, string $testsDirectory, string $filename): ?string
    {
        if ($path !== null) {
            $absolute = $this->absolute($path);

            if (!is_file($absolute)) {
                throw new InvalidArgumentException(
                    ($filename === 'resources.php' ? 'Resource' : 'Selection')
                    . ' file not found: ' . $absolute,
                );
            }

            return $absolute;
        }

        $root = rtrim($this->normalizePath($this->root), '/');
        $directory = rtrim($this->normalizePath($this->absolute($testsDirectory)), '/');

        while (true) {
            $candidate = $directory . '/' . $filename;

            if (is_file($candidate)) {
                return $candidate;
            }

            if ($directory === $root) {
                return null;
            }

            $parent = dirname($directory);

            if ($parent === $directory || !str_starts_with($parent . '/', $root . '/')) {
                return null;
            }

            $directory = $parent;
        }
    }

    /**
     * Loads the optional project bootstrap in an isolated scope.
     *
     * It runs after argument validation and before resource and selection
     * definitions, so a project autoloader is available to both.
     */
    private function loadBootstrap(string $absolute): void
    {
        try {
            (static function (string $file): void {
                require $file;
            })($absolute);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                'bootstrap failed: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private function loadResources(?string $absolute): ResourceDefinitions
    {
        if ($absolute === null) {
            return ResourceDefinitions::create();
        }

        $resources = (static fn (string $file): mixed => require $file)($absolute);

        if (!$resources instanceof ResourceDefinitions) {
            throw new InvalidArgumentException('Resource file must return ResourceDefinitions: ' . $absolute);
        }

        return $resources;
    }

    private function loadSelection(?string $absolute): SelectionConfig
    {
        if ($absolute === null) {
            // No project configuration: the built-in `tests` convention
            // applies. A custom root must declare itself in selection.php.
            return SelectionConfig::create();
        }

        $config = (static fn (string $file): mixed => require $file)($absolute);

        if (!$config instanceof SelectionConfig) {
            throw new InvalidArgumentException('Selection file must return SelectionConfig: ' . $absolute);
        }

        return $config;
    }

    /**
     * Project files first included while loading the bootstrap, resource and
     * selection files. Vendor code is already represented by composer.lock;
     * files outside the workspace cannot be tracked by Git.
     *
     * @param array<string, true> $baseline
     * @return list<string>
     */
    private function compositionIncludeInputs(array $baseline): array
    {
        $root = rtrim($this->normalizePath(realpath($this->root) ?: $this->root), '/');
        $vendorPrefix = $root . '/vendor/';
        $paths = [];

        foreach (get_included_files() as $path) {
            if (isset($baseline[$path])) {
                continue;
            }

            $real = realpath($path);
            $normalized = $this->normalizePath($real === false ? $path : $real);

            if (str_starts_with($normalized, $vendorPrefix)) {
                continue;
            }

            $paths[] = $normalized;
        }

        return $this->invalidationInputs(...$paths);
    }

    /**
     * Workspace-relative paths that must invalidate the selection.
     *
     * Files outside the project cannot be tracked by Git, so they are ignored.
     *
     * @return list<string>
     */
    private function invalidationInputs(?string ...$paths): array
    {
        $root = rtrim($this->normalizePath(realpath($this->root) ?: $this->root), '/');
        $inputs = [];

        foreach ($paths as $path) {
            if ($path === null) {
                continue;
            }

            $real = realpath($path);

            if ($real === false) {
                continue;
            }

            $real = $this->normalizePath($real);

            if (!str_starts_with($real, $root . '/')) {
                continue;
            }

            $inputs[] = substr($real, strlen($root) + 1);
        }

        return array_values(array_unique($inputs));
    }

    private function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * A nested test directory may keep its own resources file, which discovery
     * does not load: definitions resolve from the --tests root upwards. Point
     * at the file instead of failing the plan without a reason.
     */
    /**
     * @param list<DiscoveredTest> $tests
     */
    private function hintResourceResolution(PlanningResult $planning, array $tests): PlanningResult
    {
        if ($planning->errors === []) {
            return $planning;
        }

        $files = [];

        foreach ($tests as $test) {
            $files[$test->id] = $test->file;
        }

        $errors = [];

        foreach ($planning->errors as $error) {
            $message = $error['message'];
            $file = $files[$error['id']] ?? null;

            if (is_string($file) && str_contains($message, 'is not a registered resource')) {
                $candidate = $this->relativeToRoot(dirname($this->absolute($file)) . '/resources.php');

                if (is_file($this->absolute($candidate))) {
                    $message .= sprintf(
                        ' A resources.php exists next to this test file: pass --resources=%s to load it.',
                        $candidate,
                    );
                }
            }

            $errors[] = ['id' => $error['id'], 'message' => $message];
        }

        return new PlanningResult($planning->plans, $errors);
    }

    private function relativeToRoot(string $path): string
    {
        $root = rtrim($this->normalizePath($this->root), '/');
        $normalized = $this->normalizePath($path);

        if (str_starts_with($normalized, $root . '/')) {
            return substr($normalized, strlen($root) + 1);
        }

        return $normalized;
    }

    /** @param list<TestPlan> $plans */
    private function filterMatchesAny(array $plans, string $filter): bool
    {
        return array_any(
            $plans,
            static fn (TestPlan $plan): bool => preg_match($filter, $plan->definition->name) === 1
                || array_any(
                    $plan->cases,
                    static fn ($case): bool => preg_match($filter, $case->id) === 1,
                ),
        );
    }

    /**
     * @param list<TestPlan> $plans
     * @param CliOptions $options
     * @return list<TestPlan>
     */
    private function filter(array $plans, array $options): array
    {
        $filtered = [];

        foreach ($plans as $plan) {
            $tags = $plan->tags();

            if ($options['without'] !== [] && array_intersect($options['without'], $tags) !== []) {
                continue;
            }

            if ($options['requires'] !== [] && array_diff($options['requires'], $tags) !== []) {
                continue;
            }

            if ($options['filter'] !== null) {
                // Case identities are symbolic for class-based tests, so the
                // display name (including a custom #[Test] name) is matched
                // alongside: filtering follows what the user reads, not only
                // the machine identity.
                $cases = array_values(array_filter(
                    $plan->cases,
                    static fn ($case): bool => preg_match($options['filter'], $case->id) === 1
                        || preg_match($options['filter'], $plan->definition->name) === 1,
                ));

                if ($cases === []) {
                    continue;
                }

                $plan = new TestPlan($plan->id, $plan->file, $plan->definition, $cases, $plan->skipReason);
            }

            $filtered[] = $plan;
        }

        return $filtered;
    }

    private function validateRegex(string $pattern): void
    {
        set_error_handler(static fn (): bool => true);
        $valid = preg_match($pattern, '') !== false;
        restore_error_handler();

        if (!$valid) {
            throw new InvalidArgumentException('Invalid --filter regular expression: ' . $pattern);
        }
    }

    private function normalizeFilter(?string $filter): ?string
    {
        if ($filter === null || $filter === '') {
            return null;
        }

        $first = $filter[0];

        if (str_contains('/#~%@!;', $first)) {
            return $filter;
        }

        return '/' . preg_quote($filter, '/') . '/';
    }

    /**
     * @param list<string> $left
     * @param list<string> $right
     */
    private function sameDirectories(array $left, array $right): bool
    {
        /** @param array<array-key, string> $directories @return list<string> */
        $normalize = static function (array $directories): array {
            $normalized = [];

            foreach ($directories as $directory) {
                $normalized[] = rtrim(str_replace('\\', '/', $directory), '/');
            }

            $normalized = array_values(array_unique($normalized));
            sort($normalized);

            return $normalized;
        };

        return $normalize($left) === $normalize($right);
    }

    /** @param callable(TestResult): float $value */
    private function sumPhase(RunResult $result, callable $value): float
    {
        $total = 0.0;

        foreach ($result->results as $case) {
            $total += $value($case);
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private function emptyRunFinishEvent(string $emptyReason, RunResult $result): array
    {
        return [
            'emptyReason' => $emptyReason,
            'exitCode' => $result->exitCode(),
            'successful' => $result->isSuccessful(),
            'counts' => $result->counts(),
            'assertions' => $result->assertions(),
            'missing' => count($result->missingIds()),
            'planningErrors' => count($result->planningErrors),
            'runtimeErrors' => count($result->runtimeErrors),
        ];
    }

    /**
     * Reports a selection that planned no case, in text and optionally
     * JSON/JUnit. With the plan command it writes the plan document instead.
     *
     * @param array<string, float> $phases
     * @param array{selection: string, inventoryRestricted: bool, filtered: bool} $scope
     */
    private function reportEmpty(
        string $emptyReason,
        ?string $json,
        ?string $junit,
        array $phases,
        ?Selection $selection,
        array $scope,
        RunContext $runContext,
        ResourceDefinitions $resources,
        bool $plan = false,
    ): RunResult {
        fwrite(STDOUT, 'No tests selected (' . $emptyReason . ").\n");

        $emptyResult = RunResult::emptyRun($emptyReason, $runContext);

        // A plan is not an execution: it has no JUnit report and must write the
        // planning document, even when nothing was selected.
        if ($plan) {
            if ($json !== null) {
                $this->writeJson(
                    $json,
                    (new JsonPlanReporter())->document(
                        new PlanningResult([], []),
                        $phases,
                        $selection,
                        $scope,
                        $runContext,
                        $resources,
                        $emptyReason,
                        $this->root,
                    ),
                    'JSON plan',
                );
            }

            return $emptyResult;
        }

        if ($json !== null) {
            $this->writeJson($json, (new JsonReporter())->document(
                $emptyResult,
                $phases,
                $selection,
                $scope,
                $emptyReason,
            ));
        }

        if ($junit !== null) {
            $this->writeFile(
                $junit,
                (new JUnitReporter())->report($emptyResult),
                'JUnit XML report',
            );
        }

        return $emptyResult;
    }

    private function resolveBinaryPath(?string $invoked): string
    {
        if ($invoked !== null && $invoked !== '') {
            $candidate = $this->absolute($invoked);

            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return dirname(__DIR__, 2) . '/bin/kaly-tests';
    }

    private function compositionName(?string $resourcesPath): string
    {
        if ($resourcesPath === null) {
            return 'default';
        }

        $root = rtrim($this->normalizePath(realpath($this->root) ?: $this->root), '/');
        $real = $this->normalizePath(realpath($resourcesPath) ?: $resourcesPath);

        if (str_starts_with($real, $root . '/')) {
            $relative = substr($real, strlen($root) + 1);

            return $relative === 'tests/resources.php' ? 'default' : $relative;
        }

        return $real;
    }

    /** @return array<string, float> */
    private function phases(float $selectionMs, float $discoveryMs, float $planningMs): array
    {
        return [
            'selectionMs' => $selectionMs,
            'discoveryMs' => $discoveryMs,
            'planningMs' => $planningMs,
            'executionMs' => 0.0,
            'acquisitionMs' => 0.0,
            'testMs' => 0.0,
            'cleanupMs' => 0.0,
        ];
    }

    /**
     * @param CliOptions $options
     * @param list<string> $inventoryDirectories
     * @return array{selection: string, inventoryRestricted: bool, filtered: bool}
     */
    private function scope(array $options, array $inventoryDirectories, SelectionConfig $config): array
    {
        $targeted = $options['target'] !== null || $options['id'] !== null;

        return [
            'selection' => $targeted ? 'targeted' : ($options['changed'] ? 'changed' : 'full'),
            'inventoryRestricted' => $targeted || !$this->sameDirectories($inventoryDirectories, $config->testDirectories()),
            'filtered' => $options['filter'] !== null
                || $options['without'] !== []
                || $options['requires'] !== [],
        ];
    }

    /**
     * Names what narrowed this run, so a green verdict cannot be read as a
     * full validation. A changed selection that fell back to a full run is not
     * narrowed.
     *
     * @param CliOptions $options
     * @param array{selection: string, inventoryRestricted: bool, filtered: bool} $scope
     * @return list<string>
     */
    private function partialScope(array $options, array $scope, ?Selection $selection): array
    {
        $partial = [];

        if ($options['id'] !== null) {
            $partial[] = '--id';
        } elseif ($options['target'] !== null) {
            $partial[] = 'file target';
        } elseif ($scope['inventoryRestricted']) {
            $partial[] = '--tests';
        }

        if ($selection !== null && !$selection->fullRun) {
            $partial[] = '--changed';
        }

        if ($options['filter'] !== null) {
            $partial[] = '--filter';
        }

        if ($options['without'] !== []) {
            $partial[] = '--without';
        }

        if ($options['requires'] !== []) {
            $partial[] = '--requires';
        }

        return $partial;
    }

    private function exitWithEventReportingStatus(int $exitCode, ?EventStream $eventStream): int
    {
        $failure = $eventStream?->failure();

        if ($failure === null) {
            return $exitCode;
        }

        fwrite(STDERR, 'kaly-tests: event stream reporting failed and was disabled: ' . VisibleText::of($failure) . "\n");

        return 2;
    }

    private function writeJson(string $path, array $document, string $label = 'JSON report'): void
    {
        $contents = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        $this->writeFile($path, $contents, $label);
    }

    private function writeFile(string $path, string $contents, string $label): void
    {
        $this->outputPathGuard->writeAtomic($path, $contents, $label);
    }

    private function absolute(string $path): string
    {
        $path = $this->normalizePath($path);
        $root = rtrim($this->normalizePath($this->root), '/');

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return $path;
        }

        return $root . '/' . $path;
    }

    private function samePath(string $left, string $right): bool
    {
        return $this->outputPathGuard->samePath($left, $right);
    }

    private function stdoutSupportsColor(): bool
    {
        if (getenv('NO_COLOR') !== false) {
            return false;
        }

        $forceColor = getenv('FORCE_COLOR');

        if (
            $forceColor !== false
            && $forceColor !== ''
            && $forceColor !== '0'
            && strtolower($forceColor) !== 'false'
        ) {
            return true;
        }

        return $this->isAnsiTerminal(STDOUT);
    }

    /** @param resource $stream */
    private function isAnsiTerminal(mixed $stream): bool
    {
        if (getenv('TERM') === 'dumb' || !stream_isatty($stream)) {
            return false;
        }

        if (function_exists('sapi_windows_vt100_support')) {
            return sapi_windows_vt100_support($stream);
        }

        return true;
    }

    private function usage(): string
    {
        return <<<'TEXT'
Usage:
  kaly-tests [run] [options] [FILE[:LINE]]
  kaly-tests plan [options] [FILE[:LINE]]
  kaly-tests mutate FILE:LINE|FILE:START-END [test selection options]

  FILE[:LINE]           Run one test file, or the single definition at LINE
  --id=ID               Run one exact test or dataset case identity
                        (CLASS::METHOD[::CASE] for class-based tests,
                        FILE::NAME[::CASE] for functional tests)
  --tests=DIR           Test directory (default: tests)
  --resources=FILE      Resource definitions (default: <tests>/resources.php)
  --selection=FILE      Selection configuration (default: <tests>/selection.php)
  --changed[=REF]       Run tests affected by workspace changes (or changes since REF)
  --filter=REGEX        Run cases whose id or display name matches; no match is an error
  --without=TAG[,TAG]   Skip tests using any of these resource tags
  --requires=TAG[,TAG]  Run only tests using all of these tags
  --workers=N           Number of parallel worker processes (default: 1)
  --worker-timeout=SEC  Worker inactivity timeout in seconds (default: 600, 0 disables)
  --json=FILE           Write a JSON report (a plan document with the plan command)
  --junit=FILE          Write a JUnit XML report
  --events=FILE         Write streaming NDJSON execution events
  --progress            Write throttled progress to stderr
  --slowest=N           Display up to N slowest cases/resources (default: 5, 0 disables)
  --slowest-ms=N        Minimum duration shown in performance sections (default: 100, 0 disables)
  --bootstrap=FILE      Load a project bootstrap before discovery
  --help                Show this help

Plan inspection accepts composition and selection options plus --json; it
rejects execution reports, events, progress and worker configuration.

TEXT;
    }
}
