<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;

use function fwrite;
use function hrtime;
use function sprintf;

use const STDERR;

/**
 * Throttled human-readable execution progress on stderr.
 *
 * @internal
 */
final class ProgressReporter
{
    private int $completed = 0;

    private int $passed = 0;

    private int $failed = 0;

    private int $errors = 0;

    private int $skipped = 0;

    private int $reused = 0;

    private int $risky = 0;

    private int $lastWriteAtNs = 0;

    private bool $completionWritten = false;

    public function __construct(
        private readonly int $total,
        private readonly int $workers,
    ) {}

    public function start(): void
    {
        fwrite(STDERR, sprintf("Running %d case(s) with %d worker(s).\n", $this->total, $this->workers));
    }

    public function caseResult(TestResult $result): void
    {
        $this->completed++;

        if ($result->evidenceReused) {
            $this->reused++;
        } elseif ($result->status === TestStatus::Passed) {
            $this->passed++;
        } elseif ($result->status === TestStatus::Failed) {
            $this->failed++;
        } elseif ($result->status === TestStatus::Error) {
            $this->errors++;
        } elseif ($result->status === TestStatus::Skipped) {
            $this->skipped++;
        } elseif ($result->status === TestStatus::Risky) {
            $this->risky++;
        }

        $now = (int) hrtime(true);

        if ($this->completed === $this->total || $now - $this->lastWriteAtNs >= 1_000_000_000) {
            $this->lastWriteAtNs = $now;
            $this->completionWritten = $this->completed === $this->total;
            $this->write(0);
        }
    }

    public function finish(int $missing): void
    {
        if (!$this->completionWritten) {
            $this->write($missing);
        }
    }

    private function write(int $missing): void
    {
        $percent = $this->total === 0 ? 100 : (int) (($this->completed * 100) / $this->total);
        $suffix = $missing > 0 ? sprintf(', %d missing', $missing) : '';
        fwrite(STDERR, sprintf(
            "[%d/%d] %d%% — %d passed, %d failed, %d errors, %d skipped, %d reused, %d risky%s\n",
            $this->completed,
            $this->total,
            $percent,
            $this->passed,
            $this->failed,
            $this->errors,
            $this->skipped,
            $this->reused,
            $this->risky,
            $suffix,
        ));
    }
}
