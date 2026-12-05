<?php

declare(strict_types=1);

namespace Kaly\Tests\Cli;

use InvalidArgumentException;
use Kaly\Tests\Catalog\CatalogDiagnostic;
use Kaly\Tests\Catalog\CatalogIndex;
use Kaly\Tests\Catalog\CatalogParser;
use Kaly\Tests\Catalog\CatalogReporter;
use Kaly\Tests\Catalog\TestCatalog;
use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Definition\Discovery;
use Kaly\Tests\Definition\DiscoveryError;
use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Execution\Parallel\WorkerPool;
use Kaly\Tests\Execution\Parallel\WorkerRunner;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\Runner;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Validation\EnvironmentFingerprint;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\PlanningResult;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Proof\MutationCommand;
use Kaly\Tests\Reporting\EventStream;
use Kaly\Tests\Reporting\JsonPlanReporter;
use Kaly\Tests\Reporting\JsonReporter;
use Kaly\Tests\Reporting\JUnitReporter;
use Kaly\Tests\Reporting\ProgressReporter;
use Kaly\Tests\Reporting\PlanReporter;
use Kaly\Tests\Reporting\TextReporter;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\WorkerContext;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\FailedHistory;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\RunOutcome;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\Selection\SelectionConfig;
use Kaly\Tests\Selection\SelectionReporter;
use Kaly\Tests\Validation\EvidenceManifestBuilder;
use Kaly\Tests\Validation\GitEvidenceNotes;
use Kaly\Tests\Validation\ValidationFingerprinter;
use Kaly\Tests\Validation\Verification;
use Kaly\Tests\Validation\VerificationApplication;
use Kaly\Tests\Validation\VerificationStats;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_pop;
use function array_slice;
use function array_sum;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function dirname;
use function explode;
use function fwrite;
use function getmypid;
use function hrtime;
use function implode;
use function is_dir;
use function is_file;
use function json_encode;
use function mkdir;
use function preg_match;
use function preg_quote;
use function random_bytes;
use function realpath;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sort;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strpos;
use function strlen;
use function strtolower;
use function substr;
use function trim;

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
 *   failedHistory: ?string,
 *   noFailedHistory: bool,
 *   filter: ?string,
 *   without: list<string>,
 *   requires: list<string>,
 *   plan: bool,
 *   json: ?string,
 *   junit: ?string,
 *   workers: int,
 *   workerTimeout: int,
 *   workerDir: ?string,
 *   allowRisky: bool,
 *   reuseFrom: ?string,
 *   writeEvidence: ?string,
 *   evidenceProducer: string,
 *   evidenceProducerExplicit: bool,
 *   trustProducer: ?string,
 *   environmentFingerprint: ?string,
 *   events: ?string,
 *   progress: bool,
 *   target: ?string,
 *   targetLine: ?int,
 *   id: ?string,
 *   catalog: ?string,
 *   noCatalog: bool,
 *   catalogCheck: bool,
 *   requireComplete: bool,
 *   workersExplicit: bool,
 *   workerTimeoutExplicit: bool,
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

    public function __construct(private readonly string $root)
    {
        $this->runId = bin2hex(random_bytes(8));
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            return $this->execute($argv);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'kaly-tests: ' . $exception::class . ': ' . $exception->getMessage() . "\n");

            return 2;
        }
    }

    /** @param list<string> $argv */
    private function execute(array $argv): int
    {
        $arguments = array_slice($argv, 1);

        if ($this->mutationModeRequested($arguments)) {
            return (new MutationCommand(
                $this->root,
                $this->resolveBinaryPath($argv[0] ?? null),
            ))->run($arguments);
        }

        $options = $this->parse($arguments);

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

        $catalog = null;
        $catalogPath = null;
        $catalogAbsolutePath = null;

        if (!$options['noCatalog']) {
            $catalogPath = $options['catalog'];

            if ($catalogPath === null && is_file($this->absolute('tests/catalog.md'))) {
                $catalogPath = 'tests/catalog.md';
            }

            if ($catalogPath !== null) {
                $catalogAbsolutePath = $this->absolute($catalogPath);

                foreach ([
                    '--json' => $options['json'],
                    '--junit' => $options['junit'],
                    '--write-evidence' => $options['writeEvidence'],
                    '--events' => $options['events'],
                ] as $option => $outputPath) {
                    if ($outputPath !== null && $this->samePath($this->absolute($outputPath), $catalogAbsolutePath)) {
                        throw new InvalidArgumentException($option . ' would overwrite the active catalog. Choose another report path.');
                    }
                }

                $catalog = (new CatalogParser())->parseFile(
                    $catalogAbsolutePath,
                    $this->relativeToRoot($catalogAbsolutePath),
                );
            }
        }

        if ($options['catalogCheck'] && $catalog === null) {
            throw new InvalidArgumentException('--catalog-check requires an available catalog.');
        }

        // --id=Q04 names a catalog scenario rather than an execution identity.
        // It is resolved after the inventory is discovered; until then the
        // invocation behaves as a full discovery with nothing acquired.
        $scenarioId = $this->catalogScenarioTarget($options['id'], $catalog);

        if ($scenarioId !== null) {
            $options['id'] = null;
        }

        $options['filter'] = $this->normalizeFilter($options['filter']);

        if ($options['filter'] !== null) {
            $this->validateRegex($options['filter']);
        }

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
        // was passed explicitly or lives above the test directory.
        $selectionConfig = $selectionConfig->invalidateOn(...$this->invalidationInputs(
            $bootstrapPath,
            $resourcesPath,
            $selectionPath,
        ));

        // --tests restricts the inventory in every mode. A positional target or
        // exact identity is narrower still: discovery starts at its single file.
        $inventoryDirectories = $options['testsExplicit']
            ? [$options['tests']]
            : $selectionConfig->testDirectories();
        $targetFile = null;

        if ($options['target'] !== null) {
            $targetFile = $this->resolveTargetFile($options['target'], $inventoryDirectories);
        } elseif ($options['id'] !== null) {
            $targetFile = $this->resolveTargetFile(
                $this->identityFile($options['id']),
                $inventoryDirectories,
            );
        }

        $targeted = $targetFile !== null || $scenarioId !== null;
        $selection = null;
        $historyPath = $this->historyPath($options['failedHistory'], $resourcesPath);

        if ($catalogAbsolutePath !== null && $this->samePath($historyPath, $catalogAbsolutePath)) {
            throw new InvalidArgumentException('The failure-history path would overwrite the active catalog. Choose another catalog or history path.');
        }

        // The history is read for selection and written by the run. A report
        // path that resolves to it would destroy the store, and a plan would
        // poison it for the next --changed run. Reject before anything is read
        // or written, whether or not this invocation uses the history.
        $this->assertOutputsDoNotOverwriteHistory(
            $options['json'],
            $options['plan'] ? null : $options['junit'],
            $options['writeEvidence'],
            $options['events'],
            $historyPath,
        );

        $eventStream = null;

        if ($options['events'] !== null) {
            $eventStream = new EventStream($this->absolute($options['events']), $this->runId);
            $eventStream->emit('run:start', [
                'workers' => $options['workers'],
                'plan' => $options['plan'],
            ]);
        }

        $history = $options['noFailedHistory'] || $options['catalogCheck']
            ? null
            : new FailedHistory($historyPath);
        $history?->snapshot();

        // --plan is a read-only view: it may read the failure history for
        // selection, but it must not rewrite it.
        if ($history !== null && !$options['plan'] && !$targeted) {
            foreach ($history->pruneMissingFiles($this->root) as $id) {
                fwrite(STDERR, 'kaly-tests: removed missing previous failure: ' . $id . "\n");
            }
        }

        // Module conventions, maps and module dependencies still come from the
        // selection file; only the inventory start point is narrowed here.
        $discoveryPaths = $targetFile !== null ? [$targetFile] : $inventoryDirectories;
        $scope = $this->scope($options, $inventoryDirectories, $selectionConfig);

        if ($scenarioId !== null) {
            $scope['selection'] = 'targeted';
            $scope['inventoryRestricted'] = true;
        }
        $selectionMs = 0.0;

        $composition = $this->compositionName($resourcesPath);
        $runContext = new RunContext($this->runId, $composition, $options['workers']);

        if ($options['changed']) {
            $selectionStartedAt = hrtime(true);
            $changes = (new GitChanges())->read($this->root, $options['changedRef']);
            $selector = new ChangedSelector($selectionConfig, $inventoryDirectories);
            $marker = $history?->marker();

            if ($marker !== null) {
                // A partial run cannot prove what it executed. Widen the
                // selection, but keep --tests and filters: they still prevent
                // this invocation from clearing the marker.
                $selection = $selector->fullSelection(
                    $changes,
                    'previous run was incomplete: ' . implode(', ', $marker['reasons']),
                    $this->root,
                );
                fwrite(STDERR, sprintf(
                    'kaly-tests: previous run %s was incomplete; running the full selection.' . "\n",
                    $marker['runId'],
                ));
            } else {
                $previousFailures = $history?->testIds() ?? [];
                $selection = $selector->select($changes, $previousFailures, $this->root);
            }

            $selectionMs = (hrtime(true) - $selectionStartedAt) / 1_000_000;

            // Diagnostics stay off stdout, so a test that sends headers is not
            // affected by the selection report printed before execution.
            fwrite(STDERR, (new SelectionReporter())->report($selection));

            if ($history?->warning !== null) {
                fwrite(STDERR, 'kaly-tests: ' . $history->warning . "\n");
            }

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
                $this->writeEmptyEvidence($options['writeEvidence'], $options['evidenceProducer']);
                $this->reportEmpty(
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

                $eventStream?->emit('run:finish', [
                    'emptyReason' => $emptyReason,
                    'exitCode' => 0,
                    'successful' => true,
                    'counts' => ['passed' => 0, 'failed' => 0, 'error' => 0, 'skipped' => 0, 'risky' => 0],
                    'assertions' => 0,
                    'missing' => 0,
                    'planningErrors' => 0,
                    'runtimeErrors' => 0,
                    'reused' => 0,
                ]);

                return $this->exitWithEventReportingStatus(0, $eventStream);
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
        /** @var list<CatalogDiagnostic> $inventoryDiagnostics */
        $inventoryDiagnostics = [];

        try {
            $tests = (new Discovery())->discover($discoveryPaths, $this->root, true);
        } catch (DiscoveryError $error) {
            if (!$options['catalogCheck'] || $catalog === null) {
                throw $error;
            }

            $tests = [];
            $inventoryDiagnostics[] = new CatalogDiagnostic(
                'invalid-inventory',
                'Discovery failed: ' . $error->getMessage(),
            );
        }

        $discoveryMs = (hrtime(true) - $discoveryStartedAt) / 1_000_000;
        $catalogIndex = $catalog === null
            ? null
            : CatalogIndex::fromDiscovered($catalog, $tests, $this->root);

        if ($catalogIndex !== null && !$options['catalogCheck'] && $catalogIndex->diagnostics !== []) {
            $messages = [];

            foreach ($catalogIndex->diagnostics as $diagnostic) {
                $messages[] = $diagnostic->format();
            }

            throw new InvalidArgumentException("Catalog reference validation failed:
" . implode("
", $messages));
        }

        if ($scenarioId !== null && $catalogIndex !== null) {
            $options['id'] = $this->resolveCatalogScenario($catalogIndex, $scenarioId);
        }

        $targetLineDefinitionIds = null;

        if ($targetFile !== null && $options['targetLine'] !== null) {
            $targetLineDefinitionIds = [];

            foreach ($this->selectTestsAtLine($tests, $targetFile, $options['targetLine']) as $test) {
                $targetLineDefinitionIds[$test->id] = true;
            }
        }

        if ($options['id'] !== null) {
            $this->assertExactIdentity($tests, $options['id']);
        }

        if ($tests === []) {
            // A selection that promised files but discovers nothing is a
            // configuration failure, not an empty run.
            if ($options['changed'] && $selection !== null && $selection->files !== []) {
                throw new InvalidArgumentException('Selected test files produced no definitions.');
            }

            if ($options['catalogCheck'] && $catalog !== null && $catalogIndex !== null) {
                return $this->finishCatalogCheck(
                    $catalog,
                    $catalogIndex,
                    [],
                    $inventoryDiagnostics,
                    $options['json'],
                    $options['requireComplete'],
                );
            }

            $this->reportEmpty(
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
            $eventStream?->emit('run:finish', [
                'emptyReason' => 'no_tests_found',
                'exitCode' => 1,
                'successful' => false,
                'counts' => ['passed' => 0, 'failed' => 0, 'error' => 0, 'skipped' => 0, 'risky' => 0],
                'assertions' => 0,
                'missing' => 0,
                'planningErrors' => 0,
                'runtimeErrors' => 0,
                'reused' => 0,
            ]);

            return $this->exitWithEventReportingStatus(1, $eventStream);
        }

        if ($history !== null && !$options['plan']) {
            $discoveredFiles = [];
            $baseIds = [];

            foreach ($tests as $test) {
                $discoveredFiles[] = $test->file;
                $baseIds[] = $test->id;
            }

            foreach ($history->pruneUnknownTests($discoveredFiles, $baseIds) as $id) {
                fwrite(STDERR, 'kaly-tests: removed obsolete previous failure: ' . $id . "\n");
            }
        }

        $planningStartedAt = hrtime(true);
        $planning = (new Planner($resources))->planAll($tests);
        $planning = $this->hintResourceResolution($planning);
        $planningMs = (hrtime(true) - $planningStartedAt) / 1_000_000;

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

        if ($options['catalogCheck'] && $catalog !== null && $catalogIndex !== null) {
            return $this->finishCatalogCheck(
                $catalog,
                $catalogIndex,
                $effectiveErrors,
                $inventoryDiagnostics,
                $options['json'],
                $options['requireComplete'],
            );
        }

        $plannedCaseCount = 0;

        foreach ($plans as $plan) {
            $plannedCaseCount += count($plan->cases);
        }

        $catalogDefinitionMetadata = null;
        $catalogCaseMetadata = null;

        if ($catalogIndex !== null) {
            $catalogDefinitionMetadata = [];
            $catalogCaseMetadata = [];

            foreach ($plans as $plan) {
                $definitionMetadata = $catalogIndex->metadataForDefinition($plan->id);
                $catalogDefinitionMetadata[$plan->id] = $definitionMetadata;

                foreach ($plan->cases as $case) {
                    $catalogCaseMetadata[$case->id] = $definitionMetadata;
                }
            }
        }

        $eventStream?->emit('plan:complete', [
            'definitions' => count($plans),
            'cases' => $plannedCaseCount,
            'planningErrors' => count($effectiveErrors),
            'workers' => $options['workers'],
        ]);

        if ($plans === [] && $effectiveErrors === []) {
            $emptyReason = $planning->plans === [] ? 'no_tests_found' : 'excluded_by_filters';

            if ($emptyReason !== 'no_tests_found') {
                $this->writeEmptyEvidence($options['writeEvidence'], $options['evidenceProducer']);
            }

            $this->reportEmpty(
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

            $emptyExitCode = $emptyReason === 'no_tests_found' ? 1 : 0;
            $eventStream?->emit('run:finish', [
                'emptyReason' => $emptyReason,
                'exitCode' => $emptyExitCode,
                'successful' => $emptyExitCode === 0,
                'counts' => ['passed' => 0, 'failed' => 0, 'error' => 0, 'skipped' => 0, 'risky' => 0],
                'assertions' => 0,
                'missing' => 0,
                'planningErrors' => 0,
                'runtimeErrors' => 0,
                'reused' => 0,
            ]);

            return $this->exitWithEventReportingStatus($emptyExitCode, $eventStream);
        }

        if ($options['plan']) {
            fwrite(STDOUT, (new PlanReporter())->report($effective, $catalogDefinitionMetadata));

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
                        $catalogDefinitionMetadata,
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
                'reused' => 0,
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

        $executionPlans = $plans;
        $verificationStats = null;
        $verification = null;
        $verificationApplication = null;
        $evidenceBuilder = null;
        $evidenceCommit = null;
        /** @var array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>> $evidenceCases */
        $evidenceCases = [];

        if ($options['reuseFrom'] !== null || $options['writeEvidence'] !== null) {
            $notes = new GitEvidenceNotes();

            if ($options['writeEvidence'] !== null) {
                $evidenceCommit = $notes->resolveCommit($this->root, 'HEAD');
                $evidenceBuilder = new EvidenceManifestBuilder();
            }

            if ($options['reuseFrom'] !== null) {
                $evidence = $notes->load($this->root, $options['reuseFrom']);

                if ($evidence->warning !== null) {
                    fwrite(STDERR, 'kaly-tests: ' . $evidence->warning . ".
");
                }

                if ($options['trustProducer'] === null) {
                    $evidenceCases = $evidence->cases;
                } else {
                    $totalRecords = 0;
                    $trustedRecords = 0;

                    foreach ($evidence->cases as $caseId => $records) {
                        foreach ($records as $key => $record) {
                            $totalRecords++;

                            if ($record['provenance']['producer'] !== $options['trustProducer']) {
                                continue;
                            }

                            $evidenceCases[$caseId][$key] = $record;
                            $trustedRecords++;
                        }
                    }

                    if ($trustedRecords < $totalRecords) {
                        fwrite(STDERR, sprintf(
                            "kaly-tests: %d validation evidence record(s) from untrusted original producers are not trusted; executing those cases.
",
                            $totalRecords - $trustedRecords,
                        ));
                    }
                }
            }

            $verificationStats = new VerificationStats($history?->marker() !== null);
            $fingerprinter = new ValidationFingerprinter(
                $this->root,
                $bootstrapPath,
                $resourcesPath,
                $options['workers'] > 1 ? 'parallel' : 'sequential',
                $options['environmentFingerprint'],
            );
            $verification = new Verification(
                $fingerprinter,
                $verificationStats,
                $evidenceCases,
                $evidenceBuilder,
            );

            if ($options['workers'] === 1) {
                $verificationApplication = $verification->apply($plans, $history?->testIds() ?? []);
                $executionPlans = $verificationApplication->plans;
            } else {
                $verification = null;
            }
        }

        $progress = $options['progress']
            ? new ProgressReporter(count($expectedIds), $options['workers'])
            : null;
        $recordCaseStart = $eventStream === null ? null : function (string $id, int $workerId) use ($eventStream): void {
            $eventStream->emit('case:start', [
                'id' => $id,
                'workerId' => $workerId,
            ]);
        };
        $recordCaseResult = $eventStream === null && $progress === null ? null : function (TestResult $case) use ($eventStream, $progress): void {
            $eventStream?->emit('case:result', [
                'id' => $case->id,
                'status' => $case->status->value,
                'workerId' => $case->workerId,
                'assertions' => $case->assertions,
                'durationMs' => $case->durationMs,
                'evidenceStatus' => $case->evidenceReused ? 'validation-reuse' : 'executed',
                'message' => $case->message,
                'location' => $case->location,
                'definitionLocation' => JsonReporter::normalizeLocation($case->definitionLocation, $this->root),
                'callbackLocation' => JsonReporter::normalizeLocation($case->callbackLocation, $this->root),
            ]);
            $progress?->caseResult($case);
        };
        $recordWorkerError = $eventStream === null ? null : function (string $id, string $message, ?int $workerId) use ($eventStream): void {
            $eventStream->emit('worker:error', [
                'id' => $id,
                'message' => $message,
                'workerId' => $workerId,
            ]);
        };

        $parallelPlanPreparer = null;
        $parallelEvidenceUnsafe = false;

        if (($options['reuseFrom'] !== null || $options['writeEvidence'] !== null) && $options['workers'] > 1) {
            $baselineFingerprinter = new ValidationFingerprinter(
                $this->root,
                $bootstrapPath,
                $resourcesPath,
                'parallel',
                $options['environmentFingerprint'],
            );
            /** @var array<int, array{inputHash: string, fingerprint: \Kaly\Tests\Validation\DefinitionFingerprint}> $parallelInputBaseline */
            $parallelInputBaseline = [];

            foreach ($plans as $baselinePlan) {
                if ($baselinePlan->skipReason !== null || $baselinePlan->definition->reusableClasses() === null) {
                    continue;
                }

                $baselineDefinition = $baselineFingerprinter->forDefinition($baselinePlan);

                if ($baselineDefinition['fingerprint'] !== null && $baselineDefinition['fingerprint']->validationInputHash !== null) {
                    $parallelInputBaseline[spl_object_id($baselinePlan->definition)] = [
                        'inputHash' => $baselineDefinition['fingerprint']->validationInputHash,
                        'fingerprint' => $baselineDefinition['fingerprint'],
                    ];
                }
            }

            /** @param list<TestPlan> $parallelPlans
             * @param array<int, string> $workerEnvironments
             * @return list<TestPlan>
             */
            $parallelPlanPreparer = function (array $parallelPlans, array $workerEnvironments) use (
                $options,
                $bootstrapPath,
                $resourcesPath,
                $evidenceCases,
                $evidenceBuilder,
                $verificationStats,
                $history,
                $recordCaseResult,
                $baselineFingerprinter,
                $parallelInputBaseline,
                &$verification,
                &$verificationApplication,
                &$parallelEvidenceUnsafe,
            ): array {
                if ($verificationStats === null) {
                    return $parallelPlans;
                }

                $inputMutatedBeforeVerification = false;

                foreach ($parallelPlans as $parallelPlan) {
                    $baseline = $parallelInputBaseline[spl_object_id($parallelPlan->definition)] ?? null;

                    if ($baseline === null) {
                        continue;
                    }

                    $currentDefinition = $baselineFingerprinter->forDefinition($parallelPlan);
                    $currentFingerprint = $currentDefinition['fingerprint'];

                    if ($currentFingerprint === null
                        || $currentFingerprint->validationInputHash !== $baseline['inputHash']
                        || !$baselineFingerprinter->inputsUnchanged($baseline['fingerprint'])
                    ) {
                        $inputMutatedBeforeVerification = true;
                        break;
                    }
                }

                if ($inputMutatedBeforeVerification) {
                    $parallelEvidenceUnsafe = true;
                    $verificationStats->disabledReason = 'input-mutated-before-verification';
                    fwrite(STDERR, "kaly-tests: validation evidence reuse and production are disabled because validation inputs changed during parallel worker startup.\n");
                    $verification = new Verification(
                        $baselineFingerprinter,
                        $verificationStats,
                        [],
                        $evidenceBuilder,
                    );
                    $verificationApplication = new VerificationApplication($parallelPlans, [], []);

                    return $parallelPlans;
                }

                $environmentValues = array_values($workerEnvironments);
                $uniqueEnvironments = array_values(array_unique($environmentValues));
                $workerEnvironmentHash = $uniqueEnvironments[0] ?? null;
                $homogeneousEnvironment = count($uniqueEnvironments) === 1 && is_string($workerEnvironmentHash) && $workerEnvironmentHash !== '';

                if (!$homogeneousEnvironment) {
                    $parallelEvidenceUnsafe = true;
                    $verificationStats->disabledReason = 'worker-environment-heterogeneous-or-unverifiable';
                    fwrite(STDERR, "kaly-tests: validation evidence reuse and production are disabled because worker execution environments are not homogeneous or could not be verified.
");
                    $fingerprinter = new ValidationFingerprinter(
                        $this->root,
                        $bootstrapPath,
                        $resourcesPath,
                        'parallel',
                        $options['environmentFingerprint'],
                    );
                    $verification = new Verification(
                        $fingerprinter,
                        $verificationStats,
                        [],
                        $evidenceBuilder,
                    );
                    $verificationApplication = new VerificationApplication($parallelPlans, [], []);

                    return $parallelPlans;
                }

                $fingerprinter = new ValidationFingerprinter(
                    $this->root,
                    $bootstrapPath,
                    $resourcesPath,
                    'parallel',
                    $options['environmentFingerprint'],
                    $workerEnvironmentHash,
                );
                $verification = new Verification(
                    $fingerprinter,
                    $verificationStats,
                    $evidenceCases,
                    $evidenceBuilder,
                );
                $verificationApplication = $verification->apply($parallelPlans, $history?->testIds() ?? []);

                if ($recordCaseResult !== null) {
                    foreach ($verificationApplication->reusedResults as $reusedResult) {
                        $recordCaseResult($reusedResult);
                    }
                }

                return $verificationApplication->plans;
            };
        }

        $progress?->start();

        if ($verificationApplication !== null && $recordCaseResult !== null) {
            foreach ($verificationApplication->reusedResults as $reusedResult) {
                $recordCaseResult($reusedResult);
            }
        }

        $executionStartedAt = hrtime(true);
        $this->executionIncomplete = true;

        if (!$this->shutdownGuardRegistered) {
            $this->shutdownGuardRegistered = true;
            register_shutdown_function(function (): void {
                if ($this->executionIncomplete) {
                    fwrite(STDERR, "kaly-tests: test execution exited before completion; the run is incomplete.
");
                    exit(1);
                }
            });
        }

        $sequentialRuntimeErrors = [];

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
                    $options['environmentFingerprint'],
                    $parallelPlanPreparer,
                    $options['reuseFrom'] !== null || $options['writeEvidence'] !== null,
                );
                $raw = $pool->run($executionPlans, $effectiveErrors);
            } else {
                $pid = getmypid();
                $workerContext = new WorkerContext($runContext, 1, $pid === false ? 0 : $pid);
                $sequentialProbe = ($options['reuseFrom'] !== null || $options['writeEvidence'] !== null)
                    ? new EnvironmentFingerprint($options['environmentFingerprint'])
                    : null;
                $sequentialMutableEnvironment = $sequentialProbe?->mutableValidationValue();
                $raw = (new Runner($resources, $workerContext, $sequentialProbe))->run(
                    $executionPlans,
                    $recordCaseResult,
                    $recordCaseStart === null ? null : static fn (string $id) => $recordCaseStart($id, 1),
                );

                if ($sequentialProbe !== null) {
                    foreach ($raw->results as $sequentialResult) {
                        if (!is_string($sequentialResult->validationEnvironmentBefore)
                            || !is_string($sequentialResult->validationEnvironmentAfter)
                            || $sequentialResult->validationEnvironmentBefore !== $sequentialResult->validationEnvironmentAfter
                            || $sequentialResult->validationEnvironmentBefore !== $sequentialMutableEnvironment
                        ) {
                            $sequentialRuntimeErrors[] = [
                                'id' => $sequentialResult->id,
                                'message' => 'Mutable PHP environment drifted during sequential validation evidence execution.',
                            ];
                        }
                    }
                }

                if ($recordWorkerError !== null) {
                    foreach (array_merge($raw->runtimeErrors, $sequentialRuntimeErrors) as $runtimeError) {
                        $recordWorkerError($runtimeError['id'], $runtimeError['message'], 1);
                    }
                }
            }
        } finally {
            $this->executionIncomplete = false;
        }

        $executionMs = (hrtime(true) - $executionStartedAt) / 1_000_000;
        $executedResults = $raw->results;
        $runtimeErrors = array_merge($raw->runtimeErrors, $sequentialRuntimeErrors);

        if ($options['workers'] > 1 && $pool->environmentDrifted()) {
            $parallelEvidenceUnsafe = true;

            if ($verificationStats !== null && $verificationStats->disabledReason === null) {
                $verificationStats->disabledReason = 'worker-environment-drift';
            }
        }

        if ($verification !== null && $verificationApplication !== null) {
            if ($evidenceBuilder !== null && $evidenceCommit !== null) {
                foreach ($verification->collectExecutedEvidence(
                    $executedResults,
                    $verificationApplication->executedFingerprints,
                    $evidenceCommit,
                    $options['evidenceProducer'],
                    $options['workers'] > 1,
                ) as $attestationError) {
                    $runtimeErrors[] = ['id' => '<validation>', 'message' => $attestationError];
                    if ($recordWorkerError !== null) {
                        $recordWorkerError('<validation>', $attestationError, null);
                    }
                }
            }

            $executedResults = $verification->mergeResults(
                $verificationApplication->reusedResults,
                $executedResults,
                $expectedIds,
            );
        }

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

        $evidencePath = $options['writeEvidence'];

        if ($evidenceBuilder !== null && $evidenceCommit !== null && $evidencePath !== null) {
            if ($verificationStats !== null) {
                $verificationStats->manifestPublished = false;
            }

            if ($parallelEvidenceUnsafe) {
                $unsafeReason = $verificationStats?->disabledReason;
                $unsafeExplanation = match ($unsafeReason) {
                    'input-mutated-before-verification' => 'validation inputs changed during parallel worker startup',
                    'worker-environment-drift' => 'mutable worker environment drift was detected',
                    default => 'worker execution environments were not homogeneous or could not be verified',
                };
                fwrite(STDERR, 'kaly-tests: validation evidence was not written because ' . $unsafeExplanation . ".
");
            } elseif (!$result->isSuccessful($options['allowRisky'])) {
                fwrite(STDERR, "kaly-tests: validation evidence was not written because the run was not successful.
");
            } elseif ((new GitEvidenceNotes())->resolveCommit($this->root, 'HEAD') !== $evidenceCommit) {
                fwrite(STDERR, "kaly-tests: validation evidence was not written because HEAD changed during the run.
");
            } elseif (!$evidenceBuilder->writeTo(
                $this->absolute($evidencePath),
                $evidenceCommit,
                $options['evidenceProducer'],
            )) {
                throw new InvalidArgumentException(
                    'Cannot write validation evidence: ' . $this->absolute($evidencePath),
                );
            } elseif ($verificationStats !== null) {
                $verificationStats->manifestPublished = true;
            }
        }

        if ($history !== null) {
            $statuses = [];

            foreach ($result->results as $case) {
                // A validation reuse is not fresh execution evidence. It must not erase
                // a failure recorded by another run while this one was active.
                if ($case->evidenceReused) {
                    continue;
                }

                $statuses[$case->id] = $case->status;
            }

            $planningErrorIds = [];
            $plannedIds = [];

            foreach ($effectiveErrors as $error) {
                $planningErrorIds[] = $error['id'];
            }

            foreach ($plans as $plan) {
                $plannedIds[] = $plan->id;
            }

            $incompleteReasons = [];

            if ($raw->runtimeErrors !== []) {
                $incompleteReasons[] = 'worker_lifecycle';
            }

            if (!$result->isComplete()) {
                $incompleteReasons[] = 'missing_results';
            }

            $fullSelection = !$options['changed'] || ($selection !== null && $selection->fullRun);

            // Only a complete, successful, unrestricted and unfiltered run
            // covering the whole inventory may clear the incomplete marker.
            $mayClear = $result->isSuccessful($options['allowRisky'])
                && $scope['inventoryRestricted'] === false
                && !$scope['filtered']
                && $fullSelection;

            $outcome = new RunOutcome($this->runId, $incompleteReasons, $mayClear);

            $history->update($statuses, $options['allowRisky'], $planningErrorIds, $plannedIds, $outcome);

            if ($history->warning !== null) {
                fwrite(STDERR, 'kaly-tests: ' . $history->warning . "\n");
            }
        }

        $phases = [
            'selectionMs' => $selectionMs,
            'discoveryMs' => $discoveryMs,
            'planningMs' => $planningMs,
            'executionMs' => $executionMs,
            'acquisitionMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->acquisitionMs),
            'testMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->testMs),
            'cleanupMs' => $this->sumPhase($result, static fn (TestResult $case): float => $case->cleanupMs),
        ];

        $reporter = new TextReporter();
        fwrite(STDOUT, $reporter->report($result, $options['allowRisky'], $catalogCaseMetadata));
        fwrite(STDOUT, $reporter->phasesLine($phases) . "\n");

        if ($verificationStats !== null) {
            fwrite(STDOUT, $verificationStats->line() . "\n");
        }

        if ($options['json'] !== null) {
            $this->writeJson(
                $options['json'],
                (new JsonReporter())->document($result, $phases, $selection, $scope, null, $verificationStats?->document(), $this->root, $catalogCaseMetadata),
            );
        }

        if ($options['junit'] !== null) {
            $this->writeFile(
                $options['junit'],
                (new JUnitReporter())->report($result, $options['allowRisky']),
                'JUnit XML report',
            );
        }

        $exitCode = $result->exitCode($options['allowRisky']);
        $counts = $result->counts();
        $eventStream?->emit('run:finish', [
            'exitCode' => $exitCode,
            'successful' => $result->isSuccessful($options['allowRisky']),
            'counts' => $counts,
            'assertions' => $result->assertions(),
            'missing' => count($result->missingIds()),
            'planningErrors' => count($effectiveErrors),
            'runtimeErrors' => count($result->runtimeErrors),
            'reused' => $result->validationReusedCount(),
            'emptyReason' => null,
            'cases' => count($expectedIds),
        ]);

        return $this->exitWithEventReportingStatus($exitCode, $eventStream);
    }

    /** @param list<string> $arguments */
    private function mutationModeRequested(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument === '--mutate' || str_starts_with($argument, '--mutate=')) {
                return true;
            }
        }

        return false;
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
     *   failedHistory: ?string,
     *   noFailedHistory: bool,
     *   filter: ?string,
     *   without: list<string>,
     *   requires: list<string>,
     *   plan: bool,
     *   json: ?string,
     *   junit: ?string,
     *   workers: int,
     *   workerTimeout: int,
     *   workerDir: ?string,
     *   allowRisky: bool,
     *   reuseFrom: ?string,
     *   writeEvidence: ?string,
     *   evidenceProducer: string,
     *   evidenceProducerExplicit: bool,
     *   trustProducer: ?string,
     *   environmentFingerprint: ?string,
     *   events: ?string,
     *   progress: bool,
     *   target: ?string,
     *   targetLine: ?int,
     *   id: ?string,
     *   catalog: ?string,
     *   noCatalog: bool,
     *   catalogCheck: bool,
     *   requireComplete: bool,
     *   workersExplicit: bool,
     *   workerTimeoutExplicit: bool,
     *   help: bool
     * }
     */
    private function parse(array $arguments): array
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
            'failedHistory' => null,
            'noFailedHistory' => false,
            'filter' => null,
            'without' => [],
            'requires' => [],
            'plan' => false,
            'json' => null,
            'junit' => null,
            'workers' => 1,
            'workerTimeout' => WorkerPool::DEFAULT_WORKER_TIMEOUT,
            'workerDir' => null,
            'allowRisky' => false,
            'reuseFrom' => null,
            'writeEvidence' => null,
            'evidenceProducer' => 'local',
            'evidenceProducerExplicit' => false,
            'trustProducer' => null,
            'environmentFingerprint' => null,
            'events' => null,
            'progress' => false,
            'target' => null,
            'targetLine' => null,
            'id' => null,
            'catalog' => null,
            'noCatalog' => false,
            'catalogCheck' => false,
            'requireComplete' => false,
            'workersExplicit' => false,
            'workerTimeoutExplicit' => false,
            'help' => false,
        ];

        foreach ($arguments as $argument) {
            if ($argument === '--plan') {
                $options['plan'] = true;
                continue;
            }

            if ($argument === '--allow-risky') {
                $options['allowRisky'] = true;
                continue;
            }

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

            if ($argument === '--no-failed-history') {
                $options['noFailedHistory'] = true;
                continue;
            }

            if (str_starts_with($argument, '--reuse-from=')) {
                $options['reuseFrom'] = trim(substr($argument, 13));
                continue;
            }

            if (str_starts_with($argument, '--write-evidence=')) {
                $options['writeEvidence'] = $this->pathValue($argument, 17, '--write-evidence');
                continue;
            }

            if (str_starts_with($argument, '--evidence-producer=')) {
                $options['evidenceProducer'] = trim(substr($argument, 20));
                $options['evidenceProducerExplicit'] = true;

                if ($options['evidenceProducer'] === '') {
                    throw new InvalidArgumentException('--evidence-producer requires a non-empty producer name.');
                }

                continue;
            }

            if (str_starts_with($argument, '--trust-producer=')) {
                $options['trustProducer'] = trim(substr($argument, 17));

                if ($options['trustProducer'] === '') {
                    throw new InvalidArgumentException('--trust-producer requires a non-empty producer name.');
                }

                continue;
            }

            if (str_starts_with($argument, '--environment-fingerprint=')) {
                $options['environmentFingerprint'] = trim(substr($argument, 26));

                if ($options['environmentFingerprint'] === '') {
                    throw new InvalidArgumentException('--environment-fingerprint requires a non-empty value.');
                }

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

            if (str_starts_with($argument, '--failed-history=')) {
                $options['failedHistory'] = $this->pathValue($argument, 17, '--failed-history');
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

            if (str_starts_with($argument, '--catalog=')) {
                $options['catalog'] = $this->pathValue($argument, 10, '--catalog');
                continue;
            }

            if ($argument === '--no-catalog') {
                $options['noCatalog'] = true;
                continue;
            }

            if ($argument === '--catalog-check') {
                $options['catalogCheck'] = true;
                continue;
            }

            if ($argument === '--require-complete') {
                $options['requireComplete'] = true;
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

        if ($targeted && $options['testsExplicit']) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --tests.');
        }

        if ($targeted && $options['filter'] !== null) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --filter.');
        }

        if ($targeted && ($options['without'] !== [] || $options['requires'] !== [])) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --without or --requires.');
        }

        if ($options['catalog'] !== null && $options['noCatalog']) {
            throw new InvalidArgumentException('--catalog cannot be combined with --no-catalog.');
        }

        if ($options['catalogCheck'] && $options['noCatalog']) {
            throw new InvalidArgumentException('--catalog-check cannot be combined with --no-catalog.');
        }

        if ($options['requireComplete'] && !$options['catalogCheck']) {
            throw new InvalidArgumentException('--require-complete requires --catalog-check.');
        }

        if ($options['catalogCheck']) {
            $restrictions = [];

            if ($options['testsExplicit']) {
                $restrictions[] = '--tests';
            }

            if ($options['changed']) {
                $restrictions[] = '--changed';
            }

            if ($targeted) {
                $restrictions[] = 'targeting';
            }

            if ($options['filter'] !== null) {
                $restrictions[] = '--filter';
            }

            if ($options['without'] !== []) {
                $restrictions[] = '--without';
            }

            if ($options['requires'] !== []) {
                $restrictions[] = '--requires';
            }

            foreach ([
                '--plan' => $options['plan'],
                '--workers' => $options['workersExplicit'],
                '--junit' => $options['junit'] !== null,
                '--events' => $options['events'] !== null,
                '--progress' => $options['progress'],
                '--write-evidence' => $options['writeEvidence'] !== null,
                '--reuse-from' => $options['reuseFrom'] !== null,
                '--allow-risky' => $options['allowRisky'],
                '--failed-history' => $options['failedHistory'] !== null,
                '--evidence-producer' => $options['evidenceProducerExplicit'],
                '--trust-producer' => $options['trustProducer'] !== null,
                '--environment-fingerprint' => $options['environmentFingerprint'] !== null,
                '--worker-timeout' => $options['workerTimeoutExplicit'],
            ] as $option => $used) {
                if ($used) {
                    $restrictions[] = $option;
                }
            }

            if ($restrictions !== []) {
                throw new InvalidArgumentException(
                    '--catalog-check requires the complete unrestricted inventory and cannot be combined with: '
                    . implode(', ', $restrictions) . '.',
                );
            }
        }

        if ($options['plan'] && $options['writeEvidence'] !== null) {
            throw new InvalidArgumentException('--write-evidence requires real execution and cannot be combined with --plan.');
        }

        $reportOutputs = [
            '--json' => $options['json'],
            '--junit' => $options['junit'],
            '--write-evidence' => $options['writeEvidence'],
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
        if ($options['target'] !== null) {
            return dirname(TestSource::canonicalPath($this->absolute($options['target'])));
        }

        if ($options['id'] !== null) {
            return dirname(TestSource::canonicalPath($this->absolute($this->identityFile($options['id']))));
        }

        return $options['tests'];
    }

    /**
     * The catalog scenario named by --id, or null when --id is an execution
     * identity (or absent). A bare identifier without an active catalog keeps
     * the exact-identity contract, with a hint.
     */
    private function catalogScenarioTarget(?string $id, ?TestCatalog $catalog): ?string
    {
        if ($id === null || str_contains($id, '::') || preg_match(CatalogParser::IDENTIFIER_PATTERN, $id) !== 1) {
            return null;
        }

        if ($catalog === null) {
            throw new InvalidArgumentException(sprintf(
                '--id=%s looks like a catalog scenario, but no catalog is active. Pass --catalog=FILE, or the exact identity FILE::NAME.',
                $id,
            ));
        }

        if ($catalog->entry($id) === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown catalog scenario "%s" in %s.',
                $id,
                $catalog->path,
            ));
        }

        return $id;
    }

    /**
     * The canonical execution identity of the one definition implementing a
     * catalog scenario. All of its dataset cases run.
     */
    private function resolveCatalogScenario(CatalogIndex $index, string $scenarioId): string
    {
        $implementations = $index->implementations[$scenarioId] ?? [];

        if ($implementations === []) {
            throw new InvalidArgumentException(sprintf(
                'Catalog scenario "%s" is documented but has no implementation in the test inventory.',
                $scenarioId,
            ));
        }

        if (count($implementations) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Catalog scenario "%s" is ambiguous: implemented by %s.',
                $scenarioId,
                implode(', ', array_column($implementations, 'id')),
            ));
        }

        return $implementations[0]['id'];
    }

    private function identityFile(string $id): string
    {
        $separator = strpos($id, '::');

        if ($separator === false || $separator === 0) {
            throw new InvalidArgumentException(
                '--id requires an exact identity beginning with a test file followed by "::".',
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

        if (!str_ends_with(strtolower($absolute), '.test.php')) {
            throw new InvalidArgumentException('Targeted test path is not a .test.php file: ' . $path);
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
     * Validates an exact identity structurally before any history write and
     * detects identities that two definitions can produce before planning
     * removes one side of a final case-id collision.
     *
     * @param list<DiscoveredTest> $tests
     */
    private function assertExactIdentity(array $tests, string $id): void
    {
        $producers = [];

        foreach ($tests as $test) {
            $produces = $test->id === $id;

            if (!$produces && str_starts_with($id, $test->id . '::')) {
                foreach ($test->definition->cases() as $index => $case) {
                    $caseId = $test->id . '::' . ($case['name'] ?? '#' . ((int) $index + 1));

                    if ($caseId === $id) {
                        $produces = true;
                        break;
                    }
                }
            }

            if ($produces) {
                $producers[] = $test->id;
            }
        }

        if ($producers === []) {
            throw new InvalidArgumentException('Unknown exact test or case identity: ' . $id);
        }

        if (count($producers) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Ambiguous exact identity "%s" matches multiple definitions or cases: %s.',
                $id,
                implode(', ', $producers),
            ));
        }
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
    private function hintResourceResolution(PlanningResult $planning): PlanningResult
    {
        if ($planning->errors === []) {
            return $planning;
        }

        $errors = [];

        foreach ($planning->errors as $error) {
            $message = $error['message'];

            if (str_contains($message, 'is not a registered resource')) {
                $file = explode('::', $error['id'], 2)[0];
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

    /**
     * The failure history store for this invocation.
     *
     * A composition is the resources file that was actually resolved, not the
     * way the command was typed: an implicit `tests/resources.php` and an
     * explicit `--resources=tests/resources.php` share the main store, and two
     * different files never share one. A failure in one composition cannot
     * masquerade as a failure of another, and a green run cannot erase the
     * failures of the other. `--failed-history` always wins.
     */
    private function historyPath(?string $explicit, ?string $resourcesPath): string
    {
        if ($explicit !== null) {
            return $this->absolute($explicit);
        }

        if ($resourcesPath === null) {
            return $this->absolute('.kaly-tests/failed.json');
        }

        $main = $this->normalizePath($this->absolute('tests/resources.php'));

        if ($this->normalizePath($resourcesPath) === $main) {
            return $this->absolute('.kaly-tests/failed.json');
        }

        return $this->absolute('.kaly-tests/compositions/' . $this->compositionSlug($resourcesPath) . '.json');
    }

    private function writeEmptyEvidence(?string $path, string $producer): void
    {
        if ($path === null) {
            return;
        }

        $commit = (new GitEvidenceNotes())->resolveCommit($this->root, 'HEAD');

        if (!(new EvidenceManifestBuilder())->writeTo($this->absolute($path), $commit, $producer)) {
            throw new InvalidArgumentException(
                'Cannot write validation evidence: ' . $this->absolute($path),
            );
        }
    }

    /**
     * Reject a report path that resolves to the failure history.
     *
     * A plan would replace the store with a planning document, and the next
     * --changed run would silently ignore corrupted history. A run would
     * overwrite the history it just wrote. Existing files and symlinked parent
     * directories are resolved when detectable.
     */
    private function assertOutputsDoNotOverwriteHistory(
        ?string $json,
        ?string $junit,
        ?string $evidenceManifest,
        ?string $events,
        string $historyPath,
    ): void {
        $outputs = [
            '--json' => $json,
            '--junit' => $junit,
            '--write-evidence' => $evidenceManifest,
            '--events' => $events,
        ];

        foreach ($outputs as $option => $path) {
            if ($path === null || !$this->samePath($this->absolute($path), $historyPath)) {
                continue;
            }

            throw new InvalidArgumentException(sprintf(
                '%s would overwrite the failure history at %s. Choose another report path.',
                $option,
                $historyPath,
            ));
        }
    }

    /**
     * A stable, path-derived name for a composition. The content of the file is
     * deliberately not hashed: editing a factory must not orphan the history.
     */
    private function compositionSlug(string $resourcesPath): string
    {
        $root = rtrim($this->normalizePath($this->root), '/');
        $path = $this->normalizePath($resourcesPath);

        if (str_starts_with($path, $root . '/')) {
            $path = substr($path, strlen($root) + 1);
        }

        $identity = $path;

        if (str_ends_with($path, '.php')) {
            $path = substr($path, 0, -4);
        }

        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', str_replace('/', '-', $path));

        $base = $slug === null || $slug === '' ? 'composition' : $slug;

        return $base . '-' . substr(hash('sha256', $identity), 0, 12);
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
                $cases = array_values(array_filter(
                    $plan->cases,
                    static fn ($case): bool => preg_match($options['filter'], $case->id) === 1,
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

    /**
     * Writes the catalog completeness report without executing tests or
     * acquiring resources. Planning errors make the inventory incomplete;
     * catalog consistency errors remain configuration errors.
     *
     * @param list<array{id: string, message: string}> $planningErrors
     * @param list<CatalogDiagnostic> $inventoryDiagnostics
     */
    private function finishCatalogCheck(
        TestCatalog $catalog,
        CatalogIndex $index,
        array $planningErrors,
        array $inventoryDiagnostics,
        ?string $json,
        bool $requireComplete,
    ): int {
        $inventoryComplete = $inventoryDiagnostics === [] && $planningErrors === [];

        foreach ($planningErrors as $error) {
            [$file] = explode('::', $error['id'], 2);
            $inventoryDiagnostics[] = new CatalogDiagnostic(
                'invalid-inventory',
                $error['id'] . ': ' . $error['message'],
                $file,
            );
        }

        $reporter = new CatalogReporter();
        fwrite(STDOUT, $reporter->text($catalog, $index, $inventoryComplete, $inventoryDiagnostics));

        if ($json !== null) {
            $this->writeJson(
                $json,
                $reporter->document($catalog, $index, $inventoryComplete, $inventoryDiagnostics),
                'JSON catalog report',
            );
        }

        if ($index->diagnostics !== []) {
            return 2;
        }

        if (!$inventoryComplete) {
            return 1;
        }

        if ($requireComplete && $index->missingScenarioIds($catalog) !== []) {
            return 1;
        }

        return 0;
    }

    /**
     * Reports a selection that planned no case, in text and optionally
     * JSON/JUnit. With --plan it writes the plan document instead.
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
    ): void {
        fwrite(STDOUT, 'No tests selected (' . $emptyReason . ").\n");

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

            return;
        }

        $emptyResult = new RunResult([], [], 0.0, [], [], [], $runContext);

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
            $junitResult = $emptyReason === 'no_tests_found'
                ? new RunResult(
                    [],
                    [],
                    0.0,
                    [],
                    [['id' => '<discovery>', 'message' => 'No tests found in configured test directories.']],
                    [],
                    $runContext,
                )
                : $emptyResult;
            $this->writeFile(
                $junit,
                (new JUnitReporter())->report($junitResult, false),
                'JUnit XML report',
            );
        }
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

    private function exitWithEventReportingStatus(int $exitCode, ?EventStream $eventStream): int
    {
        $failure = $eventStream?->failure();

        if ($failure === null) {
            return $exitCode;
        }

        fwrite(STDERR, 'kaly-tests: event stream reporting failed and was disabled: ' . $failure . "
");

        return 2;
    }

    private function writeJson(string $path, array $document, string $label = 'JSON report'): void
    {
        $contents = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $this->writeFile($path, $contents, $label);
    }

    private function writeFile(string $path, string $contents, string $label): void
    {
        $absolute = $this->absolute($path);

        if (is_dir($absolute)) {
            throw new InvalidArgumentException('Cannot write ' . $label . ' to a directory: ' . $absolute);
        }

        $directory = dirname($absolute);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Cannot create report directory: ' . $directory);
        }

        set_error_handler(static function (int $severity, string $message): bool {
            throw new InvalidArgumentException($message);
        });

        try {
            $written = file_put_contents($absolute, $contents);
        } finally {
            restore_error_handler();
        }

        if ($written === false) {
            throw new InvalidArgumentException('Cannot write ' . $label . ': ' . $absolute);
        }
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
        $left = $this->canonicalExistingPath($left);
        $right = $this->canonicalExistingPath($right);

        return PHP_OS_FAMILY === 'Windows'
            ? strtolower($left) === strtolower($right)
            : $left === $right;
    }

    /**
     * Collapse lexical aliases, then resolve the existing file or its nearest
     * existing parent so symlinked report directories compare correctly even
     * when the output file itself does not exist yet.
     */
    private function canonicalExistingPath(string $path, int $depth = 0): string
    {
        $path = $this->normalizePath($path);

        if ($depth >= 10) {
            return $this->canonicalPath($path);
        }

        if (is_link($path)) {
            $target = readlink($path);

            if (is_string($target)) {
                $target = $this->normalizePath($target);

                if (!str_starts_with($target, '/') && preg_match('/^[A-Za-z]:\//', $target) !== 1) {
                    $target = dirname($path) . '/' . $target;
                }

                return $this->canonicalExistingPath($target, $depth + 1);
            }
        }

        $missing = [];
        $current = $path;

        $steps = 0;

        while ($steps < 64) {
            $steps++;
            $real = realpath($current);

            if ($real !== false) {
                $resolved = $this->normalizePath($real);

                for ($index = count($missing) - 1; $index >= 0; $index--) {
                    $resolved .= '/' . $missing[$index];
                }

                return $this->canonicalPath($resolved);
            }

            $base = basename($current);
            $parent = dirname($current);

            if ($base === '' || $parent === $current) {
                break;
            }

            $missing[] = $base;
            $current = $parent;
        }

        return $this->canonicalPath($path);
    }

    /**
     * Collapse `.` and `..` segments without touching the filesystem, so an
     * output path that does not exist yet can still be compared.
     */
    private function canonicalPath(string $path): string
    {
        return TestSource::canonicalPath($path);
    }

    private function usage(): string
    {
        return <<<'TEXT'
Usage: kaly-tests [options] [FILE[:LINE]]

  FILE[:LINE]           Run one test file, or the single definition at LINE
  --id=ID               Run one exact test or dataset case identity (FILE::NAME[::CASE]),
                        or, with an active catalog, the definition implementing
                        a catalog scenario (eg: --id=Q04), all its cases included
  --tests=DIR           Test directory (default: tests)
  --resources=FILE      Resource definitions (default: <tests>/resources.php)
  --selection=FILE      Selection configuration (default: <tests>/selection.php)
  --changed[=REF]       Run tests affected by workspace changes (or changes since REF)
  --failed-history=FILE Failure history (default: .kaly-tests/failed.json)
  --no-failed-history   Do not read or write the failure history
  --reuse-from=REF      Reuse validated successes attested for REF in Git notes
  --write-evidence=FILE Execute reusable cases and write validation evidence artifact
  --evidence-producer=NAME
                        Producer name written to evidence (default: local)
  --trust-producer=NAME Accept evidence only from this original producer
  --environment-fingerprint=VALUE
                        Additional explicit execution-environment identity
  --filter=REGEX        Run cases whose id matches
  --without=TAG[,TAG]   Skip tests using any of these resource tags
  --requires=TAG[,TAG]  Run only tests using all of these tags
  --catalog=FILE        Load a Markdown test catalog (default: tests/catalog.md when present)
  --no-catalog          Disable test catalog loading
  --catalog-check       Inspect catalog implementation completeness without executing tests
                        (rejects selection, targeting, execution and evidence options)
  --require-complete    Fail --catalog-check when documented scenarios are missing
  --plan                Print the plan without executing or acquiring resources
  --mutate=FILE:LINE    Experimentally mutate supported operators on LINE while
                        running the selected tests in isolated proof executions
  --mutate=FILE:START-END
                        Mutate supported operators in a targeted line range
  --require-detected    With --mutate, fail when any generated mutation survives
  --mutation-timeout=SEC
                        With --mutate, bound each isolated execution (default: 30)
  --workers=N           Number of parallel worker processes (default: 1)
  --worker-timeout=SEC  Worker inactivity timeout in seconds (default: 600, 0 disables)
  --json=FILE           Write a JSON report (a plan document with --plan)
  --junit=FILE          Write a JUnit XML report (ignored with --plan)
  --events=FILE         Write incremental NDJSON execution events
  --progress            Write throttled progress to stderr
  --allow-risky         Accept tests without assertions
  --bootstrap=FILE      Load a project bootstrap before discovery
  --help                Show this help

TEXT;
    }
}
