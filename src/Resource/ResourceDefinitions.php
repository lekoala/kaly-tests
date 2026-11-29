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
 */
final class ResourceDefinitions
{
    /** @var array<string, array{factory: Closure, release: ?Closure, tags: array<string, true>, scope: Scope}> */
    private array $definitions = [];

    public static function create(): self
    {
        return new self();
    }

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
