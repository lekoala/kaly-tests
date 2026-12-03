<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

use Kaly\Tests\Resource\RunContext;

use function array_keys;
use function count;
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

    public function validationReusedCount(): int
    {
        $total = 0;

        foreach ($this->results as $result) {
            if ($result->evidenceReused) {
                $total++;
            }
        }

        return $total;
    }

    public function isSuccessful(bool $allowRisky = false): bool
    {
        if (!$this->isComplete() || $this->planningErrors !== [] || $this->runtimeErrors !== []) {
            return false;
        }

        foreach ($this->results as $result) {
            if ($result->status === TestStatus::Failed || $result->status === TestStatus::Error) {
                return false;
            }

            if ($result->status === TestStatus::Risky && !$allowRisky) {
                return false;
            }
        }

        return true;
    }

    public function exitCode(bool $allowRisky = false): int
    {
        return $this->isSuccessful($allowRisky) ? 0 : 1;
    }

    public function summaryLine(bool $allowRisky = false): string
    {
        $counts = $this->counts();
        $line = sprintf(
            'Tests: %d, passed: %d, failed: %d, errors: %d, skipped: %d, risky: %d, assertions: %d, time: %.1f ms',
            count($this->results),
            $counts[TestStatus::Passed->value],
            $counts[TestStatus::Failed->value],
            $counts[TestStatus::Error->value],
            $counts[TestStatus::Skipped->value],
            $counts[TestStatus::Risky->value],
            $this->assertions(),
            $this->durationMs,
        );
        $reused = $this->validationReusedCount();

        if ($reused > 0) {
            $line .= sprintf(', reused: %d', $reused);
        }

        return $line;
    }
}
