<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

use Closure;
use Kaly\Tests\Type;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

use function array_keys;
use function sprintf;
use function strcasecmp;
use function strtolower;
use function trim;

/**
 * Explicit resource catalogue returned by a project's resources file.
 *
 * A factory is enough for ordinary objects. A release callback is added only
 * when the resource owns state that must be cleaned up. The scope decides the
 * lifetime: Test (default, one instance per case) or Worker (one instance for
 * the whole run).
 *
 * Resource factories do not receive a container implicitly. Unlike a factory
 * registered with kaly-di's Definitions::factory(), whose first argument is the
 * application container, a resource factory declares its dependencies as typed
 * parameters. Each such parameter is resolved recursively as another resource
 * or as a built-in run/worker context.
 */
final class ResourceDefinitions
{
    /** @var array<string, array{factory: Closure, release: ?Closure, tags: array<string, true>, scope: Scope}> */
    private array $definitions = [];

    /** @var array<string, list<string>> */
    private array $dependencyCache = [];

    /**
     * Create an empty resource catalogue.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Register the factory for one object type.
     *
     * The factory is invoked lazily when a planned case needs the resource. Its
     * typed parameters are resolved recursively as resources declared in this
     * catalogue, or as the built-in RunContext and WorkerContext types. It is
     * never invoked with the application container as an implicit argument;
     * that is the contract of kaly-di's Definitions::factory(), not of this
     * catalogue.
     *
     * The factory must return an instance of `$id`. The optional release
     * callback receives that instance during scope cleanup and cannot declare
     * additional dependencies.
     *
     * @param class-string|interface-string $id Object type requested by tests or other factories
     * @param Closure $factory Factory returning an instance of `$id`
     * @param null|Closure $release Cleanup callback receiving the released instance
     */
    public function factory(
        string $id,
        Closure $factory,
        ?Closure $release = null,
        Scope $scope = Scope::Test,
    ): self {
        if (trim($id) === '') {
            throw new ResourceException('A resource id cannot be empty.');
        }

        if ($id === WorkerContext::class || $id === RunContext::class) {
            throw new ResourceException(sprintf(
                'Resource "%s" is provided by the runtime and cannot be registered manually.',
                $id,
            ));
        }

        if (isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Resource "%s" is already defined.', $id));
        }

        $this->definitions[$id] = [
            'factory' => $factory,
            'release' => $release,
            'tags' => [],
            'scope' => $scope,
        ];

        return $this;
    }

    /**
     * Tag a registered resource for `--without` and `--requires` composition filters.
     *
     * @param class-string|interface-string $id Registered object type
     */
    public function tag(string $id, string ...$tags): self
    {
        if (!isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Cannot tag undefined resource "%s".', $id));
        }

        foreach ($tags as $tag) {
            $tag = strtolower(trim($tag));

            if ($tag === '') {
                throw new ResourceException('A resource tag cannot be empty.');
            }

            $this->definitions[$id]['tags'][$tag] = true;
        }

        return $this;
    }

    /** @internal */
    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }

    /** @internal */
    public function factoryFor(string $id): Closure
    {
        if (!isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Unknown resource "%s".', $id));
        }

        return $this->definitions[$id]['factory'];
    }

    /** @internal */
    public function releaseFor(string $id): ?Closure
    {
        if (!isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Unknown resource "%s".', $id));
        }

        return $this->definitions[$id]['release'];
    }

    /**
     * @internal
     * @return list<string>
     */
    public function tagsFor(string $id): array
    {
        if (!isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Unknown resource "%s".', $id));
        }

        return array_keys($this->definitions[$id]['tags']);
    }

    /** @internal */
    public function scopeFor(string $id): Scope
    {
        if (!isset($this->definitions[$id])) {
            throw new ResourceException(sprintf('Unknown resource "%s".', $id));
        }

        return $this->definitions[$id]['scope'];
    }

    /**
     * Static factory metadata for external analysis tooling: where each
     * factory is declared and which resource types it depends on. Factories
     * are never invoked here; this is reflection over the already loaded
     * declarations, mirroring what the planner validates before acquisition.
     *
     * First-class callables are ordinary closures at runtime, but reflection
     * still exposes their target method or function, so the provenance of
     * named factory methods survives the registration API unchanged.
     *
     * @internal
     * @return array<string, array{file: string|null, line: int|null, kind: 'closure'|'function'|'method', declaringClass: class-string|null, method: string|null, dependencies: list<string>|null, error: string|null}>
     */
    public function factoryMetadata(): array
    {
        $metadata = [];

        foreach ($this->definitions as $id => $definition) {
            $reflection = new \ReflectionFunction($definition['factory']);
            $scope = $reflection->getClosureScopeClass();
            $name = $reflection->getName();
            $file = $reflection->getFileName();
            $line = $reflection->getStartLine();
            $method = null;
            $kind = 'closure';

            // Closure-syntax factories are anonymous ("{closure...}"); a
            // first-class callable keeps the name of its target method or
            // function, which is exactly the provenance being exposed.
            if (!str_starts_with($name, '{closure')) {
                $kind = $scope !== null ? 'method' : 'function';
                $method = $name;
            }

            // Dependencies come from the single authoritative interpretation.
            // A factory that fails validation still exposes its provenance,
            // but never a misleading empty dependency list: consumers must be
            // able to distinguish an invalid factory from a valid one that
            // simply has no dependencies.
            $dependencies = null;
            $error = null;
            try {
                $dependencies = $this->factoryDependencies($id);
            } catch (ResourceException $exception) {
                $error = $exception->getMessage();
            }

            $metadata[$id] = [
                'file' => is_string($file) ? $file : null,
                'line' => is_int($line) ? $line : null,
                'kind' => $kind,
                'declaringClass' => $scope !== null ? $scope->getName() : null,
                'method' => $method,
                'dependencies' => $dependencies,
                'error' => $error,
            ];
        }

        return $metadata;
    }

    /**
     * The ordered, validated dependency types of one factory.
     *
     * This is the single interpretation of factory signatures for the whole
     * engine: the planner validates the same list it uses to build the
     * resource graph, and acquisition invokes the factory positionally with
     * exactly these types resolved. A factory parameter must be required,
     * non-nullable and typed with exactly one registered resource class or a
     * built-in runtime context; there is no implicit fallback, no variadic
     * and no by-reference parameter.
     *
     * The result is cached per resource. This is safe because a registered
     * factory can never be replaced: the catalogue itself stays open to new
     * registrations and tag updates, but an existing definition is final.
     * Only successes are cached, so a factory that fails validation because
     * one of its dependencies is not registered yet can succeed on a later
     * call once that dependency is registered.
     *
     * @internal
     * @return list<string>
     */
    public function factoryDependencies(string $id): array
    {
        if (isset($this->dependencyCache[$id])) {
            return $this->dependencyCache[$id];
        }

        $factory = $this->factoryFor($id);
        $reflection = new ReflectionFunction($factory);
        $scope = $reflection->getClosureScopeClass();
        $owner = 'resource ' . $id;
        $dependencies = [];

        foreach ($reflection->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                throw new ResourceException(sprintf(
                    'Factory for resource "%s" declares a variadic parameter $%s; variadics are not supported.',
                    $id,
                    $parameter->getName(),
                ));
            }

            if ($parameter->isPassedByReference()) {
                throw new ResourceException(sprintf(
                    'Factory for resource "%s" declares a by-reference parameter $%s; by-reference parameters are not supported.',
                    $id,
                    $parameter->getName(),
                ));
            }

            $dependencies[] = self::dependencyType($parameter, $scope, $owner, $this->has(...));
        }

        return $this->dependencyCache[$id] = $dependencies;
    }

    /**
     * @param \ReflectionClass<object>|null $scope
     * @param callable(string): bool $isRegistered
     */
    private static function dependencyType(
        ReflectionParameter $parameter,
        ?\ReflectionClass $scope,
        string $owner,
        callable $isRegistered,
    ): string {
        $name = $parameter->getName();
        $type = $parameter->getType();

        if ($type === null) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" has no type and is not provided by the dataset.',
                $name,
                $owner,
            ));
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" has an ambiguous type %s and is not provided by the dataset.',
                $name,
                $owner,
                Type::describe($type),
            ));
        }

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" is builtin (%s) and is not provided by the dataset.',
                $name,
                $owner,
                Type::describe($type),
            ));
        }

        if ($parameter->isDefaultValueAvailable()) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" has a default value. A resource parameter must be required: no implicit fallback.',
                $name,
                $owner,
            ));
        }

        if ($type->allowsNull()) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" is nullable. A resource parameter must be required: no implicit null fallback.',
                $name,
                $owner,
            ));
        }

        $className = Type::className($type, $scope);

        if (strcasecmp($className, 'Psr\\Container\\ContainerInterface') === 0) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" requests the container itself. Injecting ContainerInterface is refused.',
                $name,
                $owner,
            ));
        }

        if (!$isRegistered($className) && $className !== WorkerContext::class && $className !== RunContext::class) {
            throw new ResourceException(sprintf(
                'Parameter $%s of "%s" has type %s, which is not a registered resource.',
                $name,
                $owner,
                $className,
            ));
        }

        return $className;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function idsWithScope(Scope $scope): array
    {
        $ids = [];

        foreach ($this->definitions as $id => $definition) {
            if ($definition['scope'] === $scope) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
