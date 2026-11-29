<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use RuntimeException;
use Throwable;

use function debug_backtrace;
use function getcwd;
use function is_int;
use function is_string;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const DIRECTORY_SEPARATOR;

/**
 * An assertion that did not hold.
 *
 * The message is human text and may evolve; the context, the caller location
 * and the previous exception are the machine-readable part. The location is the
 * test file and line that called the assertion, not the throw site.
 */
final class AssertionFailure extends RuntimeException
{
    private const NAMESPACE_PREFIX = 'Kaly\\Tests\\Assertion\\';

    private readonly string $reason;

    private readonly string $callerFile;

    private readonly int $callerLine;

    public function __construct(string $reason, string $context = '', ?Throwable $previous = null)
    {
        $this->reason = $reason;
        parent::__construct(
            $context === '' ? $reason : sprintf('%s: %s', $context, $reason),
            0,
            $previous,
        );

        [$this->callerFile, $this->callerLine] = $this->locate();
    }

    /**
     * The assertion message without the context prefix.
     */
    public function reason(): string
    {
        return $this->reason;
    }

    public function callerFile(): string
    {
        return $this->callerFile;
    }

    public function callerLine(): int
    {
        return $this->callerLine;
    }

    /**
     * The caller as `path:line`, relative to the working directory when the
     * file lives under it.
     */
    public function location(): string
    {
        $file = $this->callerFile;
        $cwd = getcwd();

        if ($cwd !== false) {
            $prefix = rtrim(str_replace('\\', '/', $cwd), '/') . '/';
            $normalized = str_replace('\\', '/', $file);

            if (str_starts_with($normalized, $prefix)) {
                $file = substr($normalized, strlen($prefix));
            }
        }

        return sprintf('%s:%d', $file, $this->callerLine);
    }

    /**
     * @return array{string, int}
     */
    private function locate(): array
    {
        // A frame's file and line are its call site, so the first frame whose
        // call site is outside the assertion namespace is the test line that
        // called the assertion.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20) as $frame) {
            $file = $frame['file'] ?? null;
            $line = $frame['line'] ?? null;

            if (!is_string($file) || !is_int($line)) {
                continue;
            }

            if (str_contains($file, 'src' . DIRECTORY_SEPARATOR . 'Assertion' . DIRECTORY_SEPARATOR)) {
                continue;
            }

            return [$file, $line];
        }

        return [$this->getFile(), $this->getLine()];
    }
}
