<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

use Closure;

use function array_keys;
use function sprintf;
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
     * @return array<string, array{file: string|null, line: int|null, kind: 'closure'|'function'|'method', declaringClass: class-string|null, method: string|null, dependencies: list<string>}>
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

            $dependencies = [];

            foreach ($reflection->getParameters() as $parameter) {
                $type = $parameter->getType();

                if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                    $dependencies[] = \Kaly\Tests\Planning\Type::className($type, $scope);
                }
            }

            $metadata[$id] = [
                'file' => is_string($file) ? $file : null,
                'line' => is_int($line) ? $line : null,
                'kind' => $kind,
                'declaringClass' => $scope !== null ? $scope->getName() : null,
                'method' => $method,
                'dependencies' => $dependencies,
            ];
        }

        return $metadata;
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
