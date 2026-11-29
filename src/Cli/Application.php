<?php

declare(strict_types=1);

namespace Kaly\Tests\Cli;

use InvalidArgumentException;
use Kaly\Tests\Definition\Discovery;
use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\Runner;
use Kaly\Tests\Planning\Planner;
use Kaly\Tests\Planning\PlanningResult;
use Kaly\Tests\Planning\TestPlan;
use Kaly\Tests\Reporting\JsonReporter;
use Kaly\Tests\Reporting\PlanReporter;
use Kaly\Tests\Reporting\TextReporter;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Selection\ChangedSelector;
use Kaly\Tests\Selection\FailedHistory;
use Kaly\Tests\Selection\GitChanges;
use Kaly\Tests\Selection\Selection;
use Kaly\Tests\Selection\SelectionConfig;
use Kaly\Tests\Selection\SelectionReporter;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_slice;
use function array_sum;
use function array_unique;
use function array_values;
use function dirname;
use function explode;
use function fwrite;
use function hrtime;
use function implode;
use function is_dir;
use function is_file;
use function json_encode;
use function mkdir;
use function preg_match;
use function preg_quote;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const STDERR;

/** @internal CLI implementation, not part of the public engine surface. */
final class Application
{
    public function __construct(private readonly string $root) {}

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
        $options = $this->parse(array_slice($argv, 1));

        if ($options['help']) {
            echo $this->usage();

            return 0;
        }

        $resources = $this->loadResources($options['resources'], $options['tests'], $options['resourcesExplicit']);

        $selection = null;
        $history = $options['noFailedHistory'] ? null : new FailedHistory($this->historyPath($options['failedHistory']));

        // --plan is a read-only view: it may read the failure history for
        // selection, but it must not rewrite it.
        if ($history !== null && !$options['plan']) {
            foreach ($history->pruneMissingFiles($this->root) as $id) {
                fwrite(STDERR, 'kaly-tests: removed missing previous failure: ' . $id . "\n");
            }
        }

        // SelectionConfig::tests() is the default inventory for both a full run
        // and --changed. An explicit --tests=DIR overrides it for this run.
        $selectionConfig = SelectionConfig::create()->tests($options['tests']);

        if ($options['changed'] || !$options['testsExplicit']) {
            $selectionConfig = $this->loadSelection($options['selection'], $options['tests'], $options['selectionExplicit']);
        }

        $discoveryPaths = $options['testsExplicit']
            ? [$options['tests']]
            : $selectionConfig->testDirectories();
        $selectionMs = 0.0;

        if ($options['changed']) {
            $selectionStartedAt = hrtime(true);
            $changes = (new GitChanges())->read($this->root, $options['changedRef']);
            $previousFailures = $history?->testIds() ?? [];
            $selection = (new ChangedSelector($selectionConfig))->select($changes, $previousFailures, $this->root);
            $selectionMs = (hrtime(true) - $selectionStartedAt) / 1_000_000;

            echo (new SelectionReporter())->report($selection);

            if ($history?->warning !== null) {
                fwrite(STDERR, 'kaly-tests: ' . $history->warning . "\n");
            }

            if ($selection->isEmpty()) {
                echo "No tests selected.\n";

                if ($options['json'] !== null) {
                    $this->writeEmptyReport($options['json'], $selectionMs, 0.0, 0.0, $selection);
                }

                return 0;
            }

            $discoveryPaths = $selection->files();
        }

        $discoveryStartedAt = hrtime(true);
        $tests = (new Discovery())->discover($discoveryPaths, $this->root);
        $discoveryMs = (hrtime(true) - $discoveryStartedAt) / 1_000_000;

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
        $planningMs = (hrtime(true) - $planningStartedAt) / 1_000_000;

        $options['filter'] = $this->normalizeFilter($options['filter']);

        if ($options['filter'] !== null) {
            $this->validateRegex($options['filter']);
        }

        $plans = $this->filter($planning->plans, $options);
        $effective = new PlanningResult($plans, $planning->errors);

        if ($options['plan']) {
            echo (new PlanReporter())->report($effective);

            return $planning->errors === [] ? 0 : 1;
        }

        if ($plans === [] && $planning->errors === []) {
            echo "No tests selected.\n";

            if ($options['json'] !== null) {
                $this->writeEmptyReport($options['json'], $selectionMs, $discoveryMs, $planningMs, $selection);
            }

            return 0;
        }

        $runner = new Runner($resources);
        $executionStartedAt = hrtime(true);
        $raw = $runner->run($plans);
        $executionMs = (hrtime(true) - $executionStartedAt) / 1_000_000;

        $result = new RunResult(
            $raw->results,
            $planning->errors,
            $raw->durationMs,
            $raw->workerResources,
            $raw->runtimeErrors,
        );

        if ($history !== null) {
            $statuses = [];

            foreach ($raw->results as $case) {
                $statuses[$case->id] = $case->status;
            }

            $planningErrorIds = [];
            $plannedIds = [];

            foreach ($planning->errors as $error) {
                $planningErrorIds[] = $error['id'];
            }

            foreach ($planning->plans as $plan) {
                $plannedIds[] = $plan->id;
            }

            $history->update($statuses, $options['allowRisky'], $planningErrorIds, $plannedIds);

            if ($history->warning !== null) {
                fwrite(STDERR, 'kaly-tests: ' . $history->warning . "\n");
            }
        }

        $phases = [
            'selectionMs' => $selectionMs,
            'discoveryMs' => $discoveryMs,
            'planningMs' => $planningMs,
            'executionMs' => $executionMs,
            'acquisitionMs' => $this->sumPhase($result, 'acquisitionMs'),
            'testMs' => $this->sumPhase($result, 'testMs'),
            'cleanupMs' => $this->sumPhase($result, 'cleanupMs'),
        ];

        $reporter = new TextReporter();
        echo $reporter->report($result, $options['allowRisky']);
        echo $reporter->phasesLine($phases) . "\n";

        if ($options['json'] !== null) {
            $this->writeJson($options['json'], (new JsonReporter())->document($result, $phases, $selection));
        }

        return $result->exitCode($options['allowRisky']);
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
     *   changed: bool,
     *   changedRef: ?string,
     *   failedHistory: ?string,
     *   noFailedHistory: bool,
     *   filter: ?string,
     *   without: list<string>,
     *   requires: list<string>,
     *   plan: bool,
     *   json: ?string,
     *   allowRisky: bool,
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
            'changed' => false,
            'changedRef' => null,
            'failedHistory' => null,
            'noFailedHistory' => false,
            'filter' => null,
            'without' => [],
            'requires' => [],
            'plan' => false,
            'json' => null,
            'allowRisky' => false,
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
                $options['resources'] = substr($argument, 12);
                $options['resourcesExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--selection=')) {
                $options['selection'] = substr($argument, 12);
                $options['selectionExplicit'] = true;
                continue;
            }

            if (str_starts_with($argument, '--failed-history=')) {
                $options['failedHistory'] = substr($argument, 17);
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
                $options['json'] = substr($argument, 7);
                continue;
            }

            throw new InvalidArgumentException('Unknown option: ' . $argument);
        }

        return $options;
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

    private function loadResources(?string $path, string $testsDirectory, bool $explicit): ResourceDefinitions
    {
        if ($path === null) {
            $path = rtrim($testsDirectory, '/') . '/resources.php';
        }

        $absolute = $this->absolute($path);

        if (!is_file($absolute)) {
            if ($explicit) {
                throw new InvalidArgumentException('Resource file not found: ' . $absolute);
            }

            return ResourceDefinitions::create();
        }

        $resources = require $absolute;

        if (!$resources instanceof ResourceDefinitions) {
            throw new InvalidArgumentException('Resource file must return ResourceDefinitions: ' . $absolute);
        }

        return $resources;
    }

    private function loadSelection(?string $path, string $testsDirectory, bool $explicit): SelectionConfig
    {
        if ($path === null) {
            $path = rtrim($testsDirectory, '/') . '/selection.php';
        }

        $absolute = $this->absolute($path);

        if (!is_file($absolute)) {
            if ($explicit) {
                throw new InvalidArgumentException('Selection file not found: ' . $absolute);
            }

            return SelectionConfig::create()->tests($testsDirectory);
        }

        $config = require $absolute;

        if (!$config instanceof SelectionConfig) {
            throw new InvalidArgumentException('Selection file must return SelectionConfig: ' . $absolute);
        }

        return $config;
    }

    private function historyPath(?string $path): string
    {
        return $this->absolute($path ?? '.kaly-tests/failed.json');
    }

    /**
     * @param list<TestPlan> $plans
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

    private function sumPhase(RunResult $result, string $property): float
    {
        $total = 0.0;

        foreach ($result->results as $case) {
            $total += $case->{$property};
        }

        return $total;
    }

    /** Write a report for a run that selected no case (empty selection or filters). */
    private function writeEmptyReport(
        string $path,
        float $selectionMs,
        float $discoveryMs,
        float $planningMs,
        ?Selection $selection,
    ): void {
        $this->writeJson($path, (new JsonReporter())->document(
            new RunResult([], [], 0.0),
            [
                'selectionMs' => $selectionMs,
                'discoveryMs' => $discoveryMs,
                'planningMs' => $planningMs,
                'executionMs' => 0.0,
                'acquisitionMs' => 0.0,
                'testMs' => 0.0,
                'cleanupMs' => 0.0,
            ],
            $selection,
        ));
    }

    private function writeJson(string $path, array $document): void
    {
        $absolute = $this->absolute($path);

        if (is_dir($absolute)) {
            throw new InvalidArgumentException('Cannot write JSON report to a directory: ' . $absolute);
        }

        $directory = dirname($absolute);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Cannot create report directory: ' . $directory);
        }

        $contents = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        set_error_handler(static function (int $severity, string $message): bool {
            throw new InvalidArgumentException($message);
        });

        try {
            $written = file_put_contents($absolute, $contents);
        } finally {
            restore_error_handler();
        }

        if ($written === false) {
            throw new InvalidArgumentException('Cannot write JSON report: ' . $absolute);
        }
    }

    private function absolute(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $this->root), '/');

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return $path;
        }

        return $root . '/' . $path;
    }

    private function usage(): string
    {
        return <<<'TEXT'
Usage: kaly-tests [options]

  --tests=DIR           Test directory (default: tests)
  --resources=FILE      Resource definitions (default: <tests>/resources.php)
  --selection=FILE      Selection configuration (default: <tests>/selection.php)
  --changed[=REF]       Run tests affected by workspace changes (or changes since REF)
  --failed-history=FILE Failure history (default: .kaly-tests/failed.json)
  --no-failed-history   Do not read or write the failure history
  --filter=REGEX        Run cases whose id matches
  --without=TAG[,TAG]   Skip tests using any of these resource tags
  --requires=TAG[,TAG]  Run only tests using all of these tags
  --plan                Print the execution plan without running
  --json=FILE           Write a JSON report
  --allow-risky         Accept tests without assertions
  --bootstrap=FILE      Load a project bootstrap before discovery
  --help                Show this help

TEXT;
    }
}
