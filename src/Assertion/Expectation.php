<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use Closure;
use Countable;
use Kaly\Tests\Execution\SkipSignal;
use Throwable;

use function array_key_exists;
use function count;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;

/**
 * Typed assertion surface. Every method is explicit; there is no __call().
 *
 * A negated assertion shares the positive type check: `notToContain()` on an
 * unsupported value is an assertion error, never a passing check. The runner's
 * control signals (an expected-value failure, a dynamic skip) always traverse
 * `toThrow()` and keep their meaning.
 *
 * @template-covariant TActual
 */
final class Expectation
{
    /**
     * @param TActual $actual
     */
    public function __construct(
        private readonly mixed $actual,
        private readonly string $context = '',
    ) {}

    /**
     * @template TExpected
     * @param TExpected $expected
     * @return $this
     * @phpstan-this-out static<TExpected>
     */
    public function toBe(mixed $expected): self
    {
        Assertions::increment();

        if ($this->actual !== $expected) {
            $this->fail(sprintf('Expected %s, got %s.', Export::value($expected), Export::value($this->actual)));
        }

        return $this;
    }

    /** @return $this */
    public function notToBe(mixed $expected): self
    {
        Assertions::increment();

        if ($this->actual === $expected) {
            $this->fail(sprintf('Expected a value other than %s.', Export::value($expected)));
        }

        return $this;
    }

    /** @return $this */
    public function toEqual(mixed $expected): self
    {
        Assertions::increment();

        // Loose comparison is the assertion contract; both null and mixed operands are intentional.
        // @mago-expect analysis:mixed-operand
        // @mago-expect analysis:possibly-null-operand
        if ($this->actual != $expected) {
            $this->fail(sprintf(
                'Expected %s (loose equality), got %s.',
                Export::value($expected),
                Export::value($this->actual),
            ));
        }

        return $this;
    }

    /** @return $this */
    public function notToEqual(mixed $expected): self
    {
        Assertions::increment();

        // @mago-expect analysis:mixed-operand
        // @mago-expect analysis:possibly-null-operand
        if ($this->actual == $expected) {
            $this->fail(sprintf('Expected a value not loosely equal to %s.', Export::value($expected)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<true>
     */
    public function toBeTrue(): self
    {
        return $this->toBe(true);
    }

    /**
     * @return $this
     * @phpstan-this-out static<false>
     */
    public function toBeFalse(): self
    {
        return $this->toBe(false);
    }

    /**
     * @return $this
     * @phpstan-this-out static<null>
     */
    public function toBeNull(): self
    {
        return $this->toBe(null);
    }

    /** @return $this */
    public function notToBeNull(): self
    {
        Assertions::increment();

        if ($this->actual === null) {
            $this->fail('Expected a value other than null.');
        }

        return $this;
    }

    /**
     * @template TInstance of object
     * @param class-string<TInstance> $class
     * @return $this
     * @phpstan-this-out static<TActual&TInstance>
     */
    public function toBeInstanceOf(string $class): self
    {
        Assertions::increment();

        if (!is_object($this->actual) || !($this->actual instanceof $class)) {
            $this->fail(sprintf(
                'Expected an instance of %s, got %s.',
                $class,
                get_debug_type($this->actual),
            ));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string|array<mixed, mixed>|Countable>
     */
    public function toBeEmpty(): self
    {
        Assertions::increment();

        if (!$this->isEmpty()) {
            $this->fail(sprintf('Expected an empty value, got %s.', Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string|array<mixed, mixed>|Countable>
     */
    public function notToBeEmpty(): self
    {
        Assertions::increment();

        if ($this->isEmpty()) {
            $this->fail(sprintf('Expected a non-empty value, got %s.', Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<array<mixed, mixed>|Countable>
     */
    public function toHaveCount(int $expected): self
    {
        Assertions::increment();

        if (!is_array($this->actual) && !($this->actual instanceof Countable)) {
            $this->fail(sprintf(
                'toHaveCount() expects an array or Countable, got %s.',
                get_debug_type($this->actual),
            ));
        }

        $actual = count($this->actual);

        if ($actual !== $expected) {
            $this->fail(sprintf('Expected count %d, got %d.', $expected, $actual));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string|array<mixed, mixed>>
     */
    public function toContain(mixed $needle): self
    {
        Assertions::increment();

        if (!$this->contains($needle)) {
            $this->fail(sprintf(
                'Expected %s to contain %s.',
                get_debug_type($this->actual),
                Export::value($needle),
            ));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string|array<mixed, mixed>>
     */
    public function notToContain(mixed $needle): self
    {
        Assertions::increment();

        if ($this->contains($needle)) {
            $this->fail(sprintf(
                'Expected %s not to contain %s.',
                get_debug_type($this->actual),
                Export::value($needle),
            ));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<array<mixed, mixed>>
     */
    public function toHaveKey(int|string $key): self
    {
        Assertions::increment();

        if (!$this->hasKey($key)) {
            $this->fail(sprintf('Expected array to have key %s. Actual: %s', Export::value($key), Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<array<mixed, mixed>>
     */
    public function notToHaveKey(int|string $key): self
    {
        Assertions::increment();

        if ($this->hasKey($key)) {
            $this->fail(sprintf('Expected array not to have key %s.', Export::value($key)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string>
     */
    public function toMatch(string $pattern): self
    {
        Assertions::increment();

        if (!is_string($this->actual)) {
            $this->fail(sprintf('toMatch() expects a string, got %s.', get_debug_type($this->actual)));
        }

        if (preg_match($pattern, $this->actual) !== 1) {
            $this->fail(sprintf('Expected string to match %s. Actual: %s', $pattern, Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string>
     */
    public function toStartWith(string $prefix): self
    {
        Assertions::increment();

        if (!is_string($this->actual)) {
            $this->fail(sprintf('toStartWith() expects a string, got %s.', get_debug_type($this->actual)));
        }

        if (!str_starts_with($this->actual, $prefix)) {
            $this->fail(sprintf('Expected string to start with %s. Actual: %s', Export::value($prefix), Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<string>
     */
    public function toEndWith(string $suffix): self
    {
        Assertions::increment();

        if (!is_string($this->actual)) {
            $this->fail(sprintf('toEndWith() expects a string, got %s.', get_debug_type($this->actual)));
        }

        if (!str_ends_with($this->actual, $suffix)) {
            $this->fail(sprintf('Expected string to end with %s. Actual: %s', Export::value($suffix), Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<int|float>
     */
    public function toBeGreaterThan(int|float $expected): self
    {
        return $this->compare(static fn (int|float $actual, int|float $limit): bool => $actual > $limit, 'greater than', $expected);
    }

    /**
     * @return $this
     * @phpstan-this-out static<int|float>
     */
    public function toBeGreaterThanOrEqual(int|float $expected): self
    {
        return $this->compare(static fn (int|float $actual, int|float $limit): bool => $actual >= $limit, 'greater than or equal to', $expected);
    }

    /**
     * @return $this
     * @phpstan-this-out static<int|float>
     */
    public function toBeLessThan(int|float $expected): self
    {
        return $this->compare(static fn (int|float $actual, int|float $limit): bool => $actual < $limit, 'less than', $expected);
    }

    /**
     * @return $this
     * @phpstan-this-out static<int|float>
     */
    public function toBeLessThanOrEqual(int|float $expected): self
    {
        return $this->compare(static fn (int|float $actual, int|float $limit): bool => $actual <= $limit, 'less than or equal to', $expected);
    }

    /**
     * @return $this
     * @phpstan-this-out static<string>
     */
    public function toBeString(): self
    {
        return $this->toBeTypeOf('string', is_string($this->actual));
    }

    /**
     * @return $this
     * @phpstan-this-out static<int>
     */
    public function toBeInt(): self
    {
        return $this->toBeTypeOf('int', is_int($this->actual));
    }

    /**
     * @return $this
     * @phpstan-this-out static<float>
     */
    public function toBeFloat(): self
    {
        return $this->toBeTypeOf('float', is_float($this->actual));
    }

    /**
     * @return $this
     * @phpstan-this-out static<array<mixed, mixed>>
     */
    public function toBeArray(): self
    {
        return $this->toBeTypeOf('array', is_array($this->actual));
    }

    /**
     * @return $this
     * @phpstan-this-out static<bool>
     */
    public function toBeBool(): self
    {
        return $this->toBeTypeOf('bool', is_bool($this->actual));
    }

    /**
     * @return $this
     * @phpstan-this-out static<non-empty-string>
     */
    public function toBeFile(): self
    {
        Assertions::increment();

        if (!is_string($this->actual) || !is_file($this->actual)) {
            $this->fail(sprintf('Expected an existing file, got %s.', Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * @return $this
     * @phpstan-this-out static<non-empty-string>
     */
    public function toBeDirectory(): self
    {
        Assertions::increment();

        if (!is_string($this->actual) || !is_dir($this->actual)) {
            $this->fail(sprintf('Expected an existing directory, got %s.', Export::value($this->actual)));
        }

        return $this;
    }

    /**
     * Invoke the callable and expect an exception of the given class.
     *
     * The runner's own control signals are never captured as the expected
     * exception: an inner assertion failure stays a failure, and a dynamic skip
     * stays a skip.
     *
     * @return $this
     * @phpstan-this-out static<callable>
     */
    public function toThrow(string $expectedClass, ?string $messageContains = null): self
    {
        Assertions::increment();

        if (!is_callable($this->actual)) {
            $this->fail(sprintf('toThrow() expects a callable, got %s.', get_debug_type($this->actual)));
        }

        try {
            ($this->actual)();
        } catch (AssertionFailure | SkipSignal $signal) {
            throw $signal;
        } catch (Throwable $exception) {
            if ($exception instanceof $expectedClass) {
                if ($messageContains !== null && !str_contains($exception->getMessage(), $messageContains)) {
                    $this->fail(sprintf(
                        'Expected %s message to contain %s. Actual message: %s',
                        $expectedClass,
                        Export::value($messageContains),
                        Export::value($exception->getMessage()),
                    ), $exception);
                }

                return $this;
            }

            $this->fail(sprintf(
                'Expected %s, got %s: %s',
                $expectedClass,
                $exception::class,
                $exception->getMessage(),
            ), $exception);
        }

        $this->fail(sprintf('Expected %s, but no exception was thrown.', $expectedClass));
    }

    private function contains(mixed $needle): bool
    {
        if (is_string($this->actual)) {
            if (!is_string($needle)) {
                $this->fail('toContain() requires a string needle for a string value.');
            }

            return str_contains($this->actual, $needle);
        }

        if (is_array($this->actual)) {
            return in_array($needle, $this->actual, true);
        }

        $this->fail(sprintf('toContain() expects a string or an array, got %s.', get_debug_type($this->actual)));
    }

    private function hasKey(int|string $key): bool
    {
        if (!is_array($this->actual)) {
            $this->fail(sprintf('toHaveKey() expects an array, got %s.', get_debug_type($this->actual)));
        }

        return array_key_exists($key, $this->actual);
    }

    private function isEmpty(): bool
    {
        if (is_string($this->actual)) {
            return $this->actual === '';
        }

        if (is_array($this->actual) || $this->actual instanceof Countable) {
            return count($this->actual) === 0;
        }

        $this->fail(sprintf('toBeEmpty() expects a string, an array or a Countable, got %s.', get_debug_type($this->actual)));
    }

    /**
     * @param Closure(int|float, int|float): bool $passes
     * @return $this
     */
    private function compare(Closure $passes, string $description, int|float $expected): self
    {
        Assertions::increment();

        if (!is_int($this->actual) && !is_float($this->actual)) {
            $this->fail(sprintf('Expected a number, got %s.', get_debug_type($this->actual)));
        }

        if (!$passes($this->actual, $expected)) {
            $this->fail(sprintf(
                'Expected %s to be %s %s.',
                Export::value($this->actual),
                $description,
                Export::value($expected),
            ));
        }

        return $this;
    }

    /** @return $this */
    private function toBeTypeOf(string $type, bool $passes): self
    {
        Assertions::increment();

        if (!$passes) {
            $this->fail(sprintf('Expected a %s, got %s.', $type, get_debug_type($this->actual)));
        }

        return $this;
    }

    private function fail(string $reason, ?Throwable $previous = null): never
    {
        throw new AssertionFailure($reason, $this->context, $previous);
    }
}
