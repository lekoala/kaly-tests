<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;

use function fwrite;
use function sprintf;

use const STDERR;

/**
 * One self-updating status line on an interactive stderr.
 *
 * It is redrawn on every case start instead of on a timer: a blocked test
 * cannot trigger a redraw, so the line must already name it.
 *
 * Only the current row can be erased: a test that writes a line feed to the
 * terminal moves the cursor and leaves the previous status behind.
 *
 * @internal
 */
final class LiveProgress
{
    private const string ERASE_LINE = "\r\033[K";

    private int $completed = 0;

    private int $failed = 0;

    private int $errors = 0;

    private int $risky = 0;

    private bool $visible = false;

    public function __construct(
        private readonly int $total,
    ) {}

    /** @param string|null $id the running case, or null when several may run at once */
    public function draw(?string $id = null): void
    {
        $line = sprintf(
            '[%d/%d] %d%%',
            $this->completed,
            $this->total,
            $this->total === 0 ? 100 : (int) (($this->completed * 100) / $this->total),
        );

        foreach (['failed' => $this->failed, 'errors' => $this->errors, 'risky' => $this->risky] as $label => $count) {
            if ($count > 0) {
                $line .= ', ' . $count . ' ' . ($label === 'errors' && $count === 1 ? 'error' : $label);
            }
        }

        if ($id !== null) {
            $line .= " \u{00B7} " . VisibleText::of($id);
        }

        // Without auto-wrap the terminal clips a long identity, so the line
        // always fits on the single row that the next redraw erases.
        fwrite(STDERR, self::ERASE_LINE . "\033[?7l" . $line . "\033[?7h");
        $this->visible = true;
    }

    public function caseResult(TestResult $result): void
    {
        $this->completed++;

        match ($result->status) {
            TestStatus::Failed => $this->failed++,
            TestStatus::Error => $this->errors++,
            TestStatus::Risky => $this->risky++,
            TestStatus::Passed, TestStatus::Skipped => null,
        };
    }

    public function erase(): void
    {
        if ($this->visible) {
            fwrite(STDERR, self::ERASE_LINE);
            $this->visible = false;
        }
    }

    /** Keeps the last status readable above a message about an aborted run. */
    public function abandon(): void
    {
        if ($this->visible) {
            fwrite(STDERR, "\n");
            $this->visible = false;
        }
    }
}
