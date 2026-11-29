<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use Countable;
use Throwable;

use function array_key_exists;
use function count;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;

/**
 * Typed assertion surface. Every method is explicit; there is no __call().
 */
final class Expectation
{
    public function __construct(private readonly mixed $actual) {}

    public function toBe(mixed $expected): self
    {
        Assertions::increment();

        if ($this->actual !== $expected) {
            throw new AssertionFailure(sprintf(
                'Expected %s, got %s.',
                Export::value($expected),
                Export::value($this->actual),
            ));
        }

        return $this;
    }

    public function toEqual(mixed $expected): self
    {
        Assertions::increment();

        // Loose comparison is the assertion contract; both sides are mixed.
        // @mago-expect analysis:mixed-operand(2)
        if ($this->actual != $expected) {
            throw new AssertionFailure(sprintf(
                'Expected %s (loose equality), got %s.',
                Export::value($expected),
                Export::value($this->actual),
            ));
        }

        return $this;
    }

    public function toBeTrue(): self
    {
        return $this->toBe(true);
    }

    public function toBeFalse(): self
    {
        return $this->toBe(false);
    }

    public function toBeNull(): self
    {
        return $this->toBe(null);
    }

    public function toBeInstanceOf(string $class): self
    {
        Assertions::increment();

        if (!is_object($this->actual) || !($this->actual instanceof $class)) {
            throw new AssertionFailure(sprintf(
                'Expected an instance of %s, got %s.',
                $class,
                get_debug_type($this->actual),
            ));
        }

        return $this;
    }

    public function toHaveCount(int $expected): self
    {
        Assertions::increment();

        if (!is_array($this->actual) && !($this->actual instanceof Countable)) {
            throw new AssertionFailure(sprintf(
                'toHaveCount() expects an array or Countable, got %s.',
                get_debug_type($this->actual),
            ));
        }

        $actual = count($this->actual);

        if ($actual !== $expected) {
            throw new AssertionFailure(sprintf('Expected count %d, got %d.', $expected, $actual));
        }

        return $this;
    }

    public function toContain(mixed $needle): self
    {
        Assertions::increment();

        if (is_string($this->actual)) {
            if (!is_string($needle) || !str_contains($this->actual, $needle)) {
                throw new AssertionFailure(sprintf(
                    'Expected string to contain %s. Actual: %s',
                    Export::value($needle),
                    Export::value($this->actual),
                ));
            }

            return $this;
        }

        if (is_array($this->actual)) {
            if (!in_array($needle, $this->actual, true)) {
                throw new AssertionFailure(sprintf(
                    'Expected array to contain %s. Actual: %s',
                    Export::value($needle),
                    Export::value($this->actual),
                ));
            }

            return $this;
        }

        throw new AssertionFailure(sprintf(
            'toContain() expects a string or an array, got %s.',
            get_debug_type($this->actual),
        ));
    }

    public function toHaveKey(int|string $key): self
    {
        Assertions::increment();

        if (!is_array($this->actual) || !array_key_exists($key, $this->actual)) {
            throw new AssertionFailure(sprintf(
                'Expected array to have key %s. Actual: %s',
                Export::value($key),
                Export::value($this->actual),
            ));
        }

        return $this;
    }

    public function toMatch(string $pattern): self
    {
        Assertions::increment();

        if (!is_string($this->actual)) {
            throw new AssertionFailure(sprintf(
                'toMatch() expects a string, got %s.',
                get_debug_type($this->actual),
            ));
        }

        if (preg_match($pattern, $this->actual) !== 1) {
            throw new AssertionFailure(sprintf(
                'Expected string to match %s. Actual: %s',
                $pattern,
                Export::value($this->actual),
            ));
        }

        return $this;
    }

    public function toThrow(string $expectedClass): self
    {
        Assertions::increment();

        if (!is_callable($this->actual)) {
            throw new AssertionFailure(sprintf(
                'toThrow() expects a callable, got %s.',
                get_debug_type($this->actual),
            ));
        }

        try {
            ($this->actual)();
        } catch (Throwable $exception) {
            if ($exception instanceof $expectedClass) {
                return $this;
            }

            throw new AssertionFailure(sprintf(
                'Expected %s, got %s: %s',
                $expectedClass,
                $exception::class,
                $exception->getMessage(),
            ), 0, $exception);
        }

        throw new AssertionFailure(sprintf('Expected %s, but no exception was thrown.', $expectedClass));
    }
}
