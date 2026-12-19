<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;

use function array_keys;
use function debug_backtrace;
use function get_debug_type;
use function in_array;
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

    /** @var class-string|null */
    private ?string $testClass = null;

    /** @var class-string|null */
    private ?string $declaringClass = null;

    private ?string $testMethod = null;

    private ?string $skipReason = null;

    private readonly ?string $declarationFile;

    private readonly ?int $declarationLine;

    public function __construct(
        private readonly string $name,
        private readonly ?Closure $callback,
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
     * Create a definition bound to a class-based test method.
     *
     * No executable closure is captured. The test instance is created when the
     * case is invoked, never during discovery or planning.
     *
     * @param class-string $className
     * @param class-string $declaringClass
     * @internal
     */
    public static function forMethod(
        string $className,
        string $declaringClass,
        string $methodName,
        string $name,
        ?string $declarationFile = null,
        ?int $declarationLine = null,
    ): self {
        $definition = new self($name, null, $declarationFile, $declarationLine);
        $definition->testClass = $className;
        $definition->declaringClass = $declaringClass;
        $definition->testMethod = $methodName;

        return $definition;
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
        if ($this->callback === null) {
            throw new \LogicException('Class-based test definitions create their callback at execution time.');
        }

        return $this->callback;
    }

    /**
     * Creates the executable callback for one case.
     *
     * Class-based tests instantiate their TestCase here, never during discovery
     * or planning. The first-class method closure preserves the exact method
     * signature for invocation instead of hiding it behind a variadic adapter.
     *
     * @internal
     */
    public function createCallback(): Closure
    {
        if ($this->testClass !== null && $this->testMethod !== null) {
            $instance = (new ReflectionClass($this->testClass))->newInstance();
            return (new ReflectionMethod($this->testClass, $this->testMethod))->getClosure($instance);
        }

        return $this->callback();
    }

    /** @internal */
    public function reflection(): ReflectionFunctionAbstract
    {
        if ($this->testClass !== null && $this->testMethod !== null) {
            return new ReflectionMethod($this->testClass, $this->testMethod);
        }

        return new ReflectionFunction($this->callback());
    }

    /**
     * @internal
     * @return ReflectionClass<object>|null
     */
    public function reflectionScope(): ?ReflectionClass
    {
        $reflection = $this->reflection();

        if ($reflection instanceof ReflectionMethod) {
            return $reflection->getDeclaringClass();
        }

        if ($reflection instanceof ReflectionFunction) {
            return $reflection->getClosureScopeClass();
        }

        return null;
    }

    /** @internal */
    public function isMethod(): bool
    {
        return $this->testClass !== null && $this->testMethod !== null;
    }

    /**
     * @internal
     * @return class-string|null
     */
    public function testClass(): ?string
    {
        return $this->testClass;
    }

    /**
     * The class that declares the test method. It differs from the executed
     * class for an inherited contract method, and equals it otherwise.
     *
     * @internal
     * @return class-string|null
     */
    public function declaringClass(): ?string
    {
        return $this->declaringClass;
    }

    /**
     * The canonical execution identity of a class-based test: the fully
     * qualified executed class and method, without any file component.
     *
     * @internal
     */
    public function canonicalIdentity(): ?string
    {
        if (!$this->isMethod()) {
            return null;
        }

        return $this->testClass . '::' . $this->testMethod;
    }

    /** @internal */
    public function testMethod(): ?string
    {
        return $this->testMethod;
    }

    /**
     * Machine-readable declaration metadata for JSON reports and catalogs.
     *
     * @internal
     * @return array{declarationKind: 'closure'|'method', class: class-string|null, declaringClass: class-string|null, method: ?string, name: string}
     */
    public function declarationMetadata(): array
    {
        return [
            'declarationKind' => $this->isMethod() ? 'method' : 'closure',
            'class' => $this->testClass,
            'declaringClass' => $this->declaringClass,
            'method' => $this->testMethod,
            'name' => $this->name,
        ];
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
}
