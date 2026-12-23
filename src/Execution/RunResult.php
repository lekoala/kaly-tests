<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Tests\Resource\RunContext;

use function array_any;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function implode;
use function sprintf;

/** @internal */
final class RunResult
{
    /**
     * @param list<TestResult> $results
     * @param list<array{id: string, message: string}> $planningErrors
     * @param list<string> $workerResources
     * @param list<array{id: string, message: string}> $runtimeErrors
     * @param list<string> $expectedIds
     * @param list<array{id: int, pid: int, cases: int, durationMs: float, busyMs: float, idleMs: float, status: string, exitCode: ?int, started: bool}> $workers
     * @param array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> $resourceStats
     */
    public function __construct(
        public readonly array $results,
        public readonly array $planningErrors,
        public readonly float $durationMs,
        public readonly array $workerResources = [],
        public readonly array $runtimeErrors = [],
        public readonly array $expectedIds = [],
        public readonly ?RunContext $runContext = null,
        public readonly array $workers = [],
        public readonly array $resourceStats = [],
    ) {}

    /**
     * Builds the canonical empty run used by every output. Inventory absence
     * is an explicit run error; a scope emptied by an otherwise valid
     * selection is vacuously successful but remains marked by its empty reason.
     */
    public static function emptyRun(string $emptyReason, RunContext $runContext): self
    {
        return new self(
            [],
            [],
            0.0,
            [],
            $emptyReason === 'no_tests_found'
                ? [['id' => '<discovery>', 'message' => 'No tests found in configured test directories.']]
                : [],
            [],
            $runContext,
        );
    }

    /**
     * Planned case ids that produced no terminal result.
     *
     * Expected ids are supplied by the caller that built the plan. A missing
     * result is never a silent pass: the run is incomplete and unsuccessful.
     *
     * @return list<string>
     */
    public function missingIds(): array
    {
        if ($this->expectedIds === []) {
            return [];
        }

        $received = [];

        foreach ($this->results as $result) {
            $received[$result->id] = true;
        }

        $missing = [];

        foreach ($this->expectedIds as $id) {
            if (!isset($received[$id])) {
                $missing[$id] = true;
            }
        }

        return array_keys($missing);
    }

    public function isComplete(): bool
    {
        if ($this->missingIds() !== []) {
            return false;
        }

        $seen = [];

        foreach ($this->results as $result) {
            if (isset($seen[$result->id])) {
                return false;
            }

            $seen[$result->id] = true;
        }

        return true;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = [
            TestStatus::Passed->value => 0,
            TestStatus::Failed->value => 0,
            TestStatus::Error->value => 0,
            TestStatus::Skipped->value => 0,
            TestStatus::Risky->value => 0,
        ];

        foreach ($this->results as $result) {
            $counts[$result->status->value]++;
        }

        return $counts;
    }

    public function assertions(): int
    {
        $total = 0;

        foreach ($this->results as $result) {
            $total += $result->assertions;
        }

        return $total;
    }

    public function isSuccessful(): bool
    {
        if (!$this->isComplete() || $this->planningErrors !== [] || $this->runtimeErrors !== []) {
            return false;
        }

        return !array_any(
            $this->results,
            static fn (TestResult $result): bool => $result->status === TestStatus::Failed
                || $result->status === TestStatus::Error
                || $result->status === TestStatus::Risky,
        );
    }

    public function exitCode(): int
    {
        return $this->isSuccessful() ? 0 : 1;
    }

    /**
     * The verdict that closes every executed text report. It must stay
     * truthful when it is the only line read: every cause of an unsuccessful
     * run is counted, and a narrowed scope is named.
     *
     * @param list<string> $partial what narrowed the scope of this run
     */
    public function summaryLine(array $partial = []): string
    {
        $total = count($this->results);
        $counts = $this->counts();
        $missing = count($this->missingIds());
        $planningErrors = count($this->planningErrors);
        $runtimeErrors = count($this->runtimeErrors);
        $duplicates = $total - count(array_unique(array_map(static fn (TestResult $result): string => $result->id, $this->results)));

        $outcomes = [
            [$counts[TestStatus::Passed->value], 'passed'],
            [$counts[TestStatus::Failed->value], 'failed'],
            [$counts[TestStatus::Error->value], $counts[TestStatus::Error->value] === 1 ? 'error' : 'errors'],
            [$counts[TestStatus::Risky->value], 'risky'],
            [$counts[TestStatus::Skipped->value], 'skipped'],
            [$missing, 'missing'],
            [$duplicates, $duplicates === 1 ? 'duplicate result' : 'duplicate results'],
            [$planningErrors, $planningErrors === 1 ? 'planning error' : 'planning errors'],
            [$runtimeErrors, $runtimeErrors === 1 ? 'runtime error' : 'runtime errors'],
        ];
        $breakdown = [];

        foreach ($outcomes as [$count, $label]) {
            if ($count > 0) {
                $breakdown[] = $count . ' ' . $label;
            }
        }

        $successful = $this->isSuccessful();
        $assertions = $this->assertions();
        $line = ($successful ? 'OK' : 'FAILED') . '  ' . $total . ($total === 1 ? ' test' : ' tests');

        if (!$successful || $counts[TestStatus::Passed->value] !== $total) {
            $line .= ': ' . implode(', ', $breakdown);
        }

        $line .= ', ' . $assertions . ($assertions === 1 ? ' assertion' : ' assertions');
        $line .= $this->durationMs < 1000.0
            ? sprintf(', %.1f ms', $this->durationMs)
            : sprintf(', %.2f s', $this->durationMs / 1000.0);

        return $partial === [] ? $line : $line . ' (partial: ' . implode(', ', $partial) . ')';
    }
}
