<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

use Closure;
use Kaly\Di\Injector;
use Psr\Container\ContainerInterface;
use Throwable;

use function array_fill_keys;
use function array_key_exists;
use function array_map;
use function array_reverse;
use function get_debug_type;
use function implode;
use function sprintf;

/**
 * Restrictive PSR-11 container for one scope.
 *
 * A test container only allows the ids computed by the planner, builds test
 * resources lazily for the duration of one case, and delegates worker resources
 * to the shared worker container. A worker container builds worker resources
 * once for the whole run and refuses test-scope resources, because a longer
 * lifetime cannot depend on a shorter one.
 *
 * @internal
 */
final class ResourceContainer implements ContainerInterface
{
    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var list<array{id: string, release: ?Closure}> */
    private array $acquired = [];

    /** @var array<string, true> */
    private array $acquiring = [];

    /** @var list<string> */
    private array $acquiringOrder = [];

    private bool $invalidated = false;

    private string $invalidatedReason = '';

    /** @var list<string> */
    private array $invalidationErrors = [];

    private readonly Injector $injector;

    /**
     * @param array<string, true> $allowed
     */
    public function __construct(
        private readonly ResourceDefinitions $definitions,
        private readonly array $allowed,
        private readonly ?self $worker = null,
        private readonly bool $workerScope = false,
    ) {
        $this->injector = new Injector($this);
    }

    public static function worker(ResourceDefinitions $definitions): self
    {
        return new self(
            $definitions,
            array_fill_keys($definitions->idsWithScope(Scope::Worker), true),
            null,
            true,
        );
    }

    public function has(string $id): bool
    {
        if (!$this->definitions->has($id)) {
            return false;
        }

        if ($this->workerScope && $this->definitions->scopeFor($id) === Scope::Test) {
            return false;
        }

        return isset($this->allowed[$id]);
    }

    public function get(string $id): mixed
    {
        if (!$this->definitions->has($id)) {
            throw new ResourceException(sprintf('Unknown resource "%s".', $id));
        }

        if ($this->workerScope && $this->definitions->scopeFor($id) === Scope::Test) {
            throw new ResourceException(sprintf(
                'Test-scope resource "%s" cannot be acquired in the worker scope; '
                . 'a worker resource cannot depend on a test resource.',
                $id,
            ));
        }

        if (!isset($this->allowed[$id])) {
            throw new ResourceException(sprintf('Resource "%s" is not allowed for this test.', $id));
        }

        if ($this->invalidated) {
            throw new ResourceException($this->invalidatedReason);
        }

        if (!$this->workerScope && $this->definitions->scopeFor($id) === Scope::Worker) {
            if ($this->worker === null) {
                throw new ResourceException(sprintf(
                    'Worker resource "%s" requires a worker scope, but this container has none.',
                    $id,
                ));
            }

            return $this->worker->get($id);
        }

        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (isset($this->acquiring[$id])) {
            throw new ResourceException(sprintf(
                'Circular resource dependency: %s -> %s.',
                implode(' -> ', $this->acquiringOrder),
                $id,
            ));
        }

        $this->acquiring[$id] = true;
        $this->acquiringOrder[] = $id;

        try {
            $instance = $this->injector->invoke($this->definitions->factoryFor($id));

            if (!$instance instanceof $id) {
                throw new ResourceException(sprintf(
                    'Factory for resource "%s" returned %s; expected an instance of "%s".',
                    $id,
                    get_debug_type($instance),
                    $id,
                ));
            }
        } catch (Throwable $exception) {
            unset($this->acquiring[$id]);
            array_pop($this->acquiringOrder);

            if ($this->workerScope) {
                $this->invalidate($exception);
            }

            throw $exception;
        }

        unset($this->acquiring[$id]);
        array_pop($this->acquiringOrder);

        $this->instances[$id] = $instance;
        $this->acquired[] = ['id' => $id, 'release' => $this->definitions->releaseFor($id)];

        return $instance;
    }

    /** @return list<string> */
    public function acquiredIds(): array
    {
        return array_map(static fn (array $entry): string => $entry['id'], $this->acquired);
    }

    /**
     * A test resource that failed to clean up may have left the shared worker
     * in an unknown state. The engine cannot inspect the resource contract, so
     * it refuses every later acquisition instead of letting a case pass for the
     * wrong reason. The worker is still released at the end of the run.
     */
    public function invalidateAfterCleanupFailure(Throwable $cause): void
    {
        if ($this->invalidated) {
            return;
        }

        $this->invalidated = true;
        $this->invalidatedReason = 'Worker resources were invalidated after a test cleanup failure: '
            . $cause->getMessage();
    }

    /**
     * Cleanup failures that happened while invalidating a worker scope.
     *
     * The worker is already poisoned; these messages let the runner report the
     * secondary error instead of losing it inside the invalidation reason.
     *
     * @return list<string>
     */
    public function takeInvalidationErrors(): array
    {
        $errors = $this->invalidationErrors;
        $this->invalidationErrors = [];

        return $errors;
    }

    public function release(): void
    {
        $errors = [];

        try {
            foreach (array_reverse($this->acquired) as $entry) {
                $release = $entry['release'];

                if ($release === null) {
                    continue;
                }

                try {
                    $release($this->instances[$entry['id']]);
                } catch (Throwable $exception) {
                    $errors[] = sprintf('%s: %s', $entry['id'], $exception->getMessage());
                }
            }
        } finally {
            $this->acquired = [];
            $this->instances = [];
        }

        if ($errors !== []) {
            throw new ResourceException('Resource cleanup failed: ' . implode('; ', $errors));
        }
    }

    /**
     * A failed worker acquisition leaves a partially prepared scope. Releasing
     * it now prevents a later case from using half-initialised shared state,
     * and poisons the scope so every later acquisition fails loudly.
     */
    private function invalidate(Throwable $cause): void
    {
        $this->invalidated = true;
        $this->invalidatedReason = 'Worker resources were invalidated after a failed acquisition: '
            . $cause->getMessage();

        try {
            $this->release();
        } catch (Throwable $cleanup) {
            $this->invalidatedReason .= '; worker cleanup failed: ' . $cleanup->getMessage();
            $this->invalidationErrors[] = 'Worker cleanup failed: ' . $cleanup->getMessage();
        }
    }
}
