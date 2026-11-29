<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use Closure;
use InvalidArgumentException;

use function get_debug_type;
use function is_array;
use function is_string;
use function sprintf;
use function trim;

/**
 * One test definition returned by a test file.
 *
 * Definitions are plain values: the file returns them, nothing registers them
 * globally. Discovery freezes them before planning.
 */
final class TestDefinition
{
    /** @var list<array{name: ?string, arguments: array<int|string, mixed>}> */
    private array $cases = [];

    private ?string $skipReason = null;

    public function __construct(
        private readonly string $name,
        private readonly Closure $callback,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A test definition requires a non-empty name.');
        }
    }

    /**
     * Add positional or named dataset rows. Each argument is one case.
     *
     * @param array<int|string, mixed> ...$rows
     */
    public function with(array ...$rows): self
    {
        foreach ($rows as $row) {
            $this->cases[] = ['name' => null, 'arguments' => $row];
        }

        return $this;
    }

    /** @param array<int|string, mixed> $arguments */
    public function withNamed(string $name, array $arguments = []): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A named dataset case requires a non-empty name.');
        }

        $this->cases[] = ['name' => $name, 'arguments' => $arguments];

        return $this;
    }

    /**
     * Add dataset cases from any iterable. A string key names the case, an
     * integer key leaves it anonymous. The iterable is consumed at definition
     * time, before planning, so it must be data and not a fixture.
     *
     * @param iterable<array<int|string, mixed>> $cases
     */
    public function withDataset(iterable $cases): self
    {
        foreach ($cases as $key => $arguments) {
            if (is_string($key)) {
                $this->withNamed($key, $arguments);
            } else {
                $this->cases[] = ['name' => null, 'arguments' => $arguments];
            }
        }

        return $this;
    }

    public function skip(string $reason): self
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A skipped test requires a reason.');
        }

        $this->skipReason = $reason;

        return $this;
    }

    /** @internal */
    public function name(): string
    {
        return $this->name;
    }

    /** @internal */
    public function callback(): Closure
    {
        return $this->callback;
    }

    /**
     * @internal
     * @return list<array{name: ?string, arguments: array<int|string, mixed>}>
     */
    public function cases(): array
    {
        return $this->cases;
    }

    /** @internal */
    public function hasCases(): bool
    {
        return $this->cases !== [];
    }

    /** @internal */
    public function skipReason(): ?string
    {
        return $this->skipReason;
    }
}
