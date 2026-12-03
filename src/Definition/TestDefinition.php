<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use Closure;
use InvalidArgumentException;

use function array_keys;
use function debug_backtrace;
use function get_debug_type;
use function is_array;
use function is_int;
use function is_string;
use function sprintf;
use function trim;

use const DEBUG_BACKTRACE_IGNORE_ARGS;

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

    /** @var list<string>|null */
    private ?array $reusableClasses = null;

    /** @var list<string> */
    private array $dependencyFiles = [];

    private readonly ?string $declarationFile;

    private readonly ?int $declarationLine;

    public function __construct(
        private readonly string $name,
        private readonly Closure $callback,
        ?string $declarationFile = null,
        ?int $declarationLine = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A test definition requires a non-empty name.');
        }

        if ($declarationFile === null || $declarationLine === null) {
            $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
            /** @var array{file?: string, line?: int} $frame */
            $frame = $frames === [] ? [] : $frames[0];
            $declarationFile ??= is_string($frame['file'] ?? null) ? $frame['file'] : null;
            $declarationLine ??= is_int($frame['line'] ?? null) ? $frame['line'] : null;
        }

        $this->declarationFile = $declarationFile;
        $this->declarationLine = $declarationLine;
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

    /**
     * Permit reuse of a successful validation when its relevant inputs and
     * execution conditions remain equivalent.
     *
     * This is an explicit author contract: the engine does not prove purity
     * and does not discover transitive dependencies. The class list is the
     * current experimental validation boundary, not a promise that this will
     * always be the only way to declare application dependencies.
     */
    public function reusable(string ...$classes): self
    {
        $declared = [];

        foreach ($this->reusableClasses ?? [] as $class) {
            $declared[$class] = true;
        }

        foreach ($classes as $class) {
            $class = trim($class);

            if ($class === '') {
                throw new InvalidArgumentException('A reusable dependency requires a non-empty class name.');
            }

            $declared[$class] = true;
        }

        $this->reusableClasses = array_keys($declared);

        return $this;
    }

    /**
     * Declare exact project-relative file inputs for validation evidence.
     *
     * File dependencies do not imply reuse eligibility by themselves: reusable()
     * remains the explicit opt-in. Paths are resolved and validated by the
     * evidence fingerprinter so definitions stay independent of the checkout.
     */
    public function dependsOnFiles(string ...$files): self
    {
        $declared = [];

        foreach ($this->dependencyFiles as $file) {
            $declared[$file] = true;
        }

        foreach ($files as $file) {
            if (trim($file) === '') {
                throw new InvalidArgumentException('A file dependency requires a non-empty path.');
            }

            $declared[$file] = true;
        }

        $this->dependencyFiles = array_keys($declared);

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

    /** @internal */
    public function declarationFile(): ?string
    {
        return $this->declarationFile;
    }

    /** @internal */
    public function declarationLine(): ?int
    {
        return $this->declarationLine;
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

    /**
     * @internal
     * @return list<string>|null
     */
    public function reusableClasses(): ?array
    {
        return $this->reusableClasses;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function dependencyFiles(): array
    {
        return $this->dependencyFiles;
    }
}
