<?php

declare(strict_types=1);

namespace Kaly\Tests\Smoke;

use RuntimeException;

use function array_pop;
use function Kaly\Tests\skip;

final class Tracked
{
    public static int $constructed = 0;

    public static int $released = 0;

    /** @var list<string> */
    public static array $releaseOrder = [];

    public readonly int $id;

    private function __construct(int $id)
    {
        $this->id = $id;
    }

    public static function create(): self
    {
        self::$constructed++;

        return new self(self::$constructed);
    }

    public function release(): void
    {
        self::$released++;
        self::$releaseOrder[] = 'tracked';
    }

    public static function reset(): void
    {
        self::$constructed = 0;
        self::$released = 0;
        self::$releaseOrder = [];
    }
}

final class Dependent
{
    public function __construct(public readonly Tracked $tracked) {}

    public function release(): void
    {
        Tracked::$releaseOrder[] = 'dependent';
    }
}

final class FailingResource
{
    public function __construct()
    {
        throw new RuntimeException('factory failed');
    }
}

final class CleanupFailing
{
    public function release(): void
    {
        throw new RuntimeException('cleanup failed');
    }
}

final class CycleA
{
    public function __construct(public readonly CycleB $b) {}
}

final class CycleB
{
    public function __construct(public readonly CycleA $a) {}
}

final class WorkerResource
{
    public static int $constructed = 0;

    public static int $released = 0;

    /** @var list<string> */
    public static array $releaseOrder = [];

    public readonly int $id;

    public bool $closed = false;

    private function __construct(int $id)
    {
        $this->id = $id;
    }

    public static function create(): self
    {
        self::$constructed++;

        return new self(self::$constructed);
    }

    public function release(): void
    {
        $this->closed = true;
        self::$released++;
        self::$releaseOrder[] = 'worker';
    }

    public static function reset(): void
    {
        self::$constructed = 0;
        self::$released = 0;
        self::$releaseOrder = [];
    }
}

final class WorkerDependent
{
    public static int $released = 0;

    public function __construct(public readonly WorkerResource $worker) {}

    public function release(): void
    {
        self::$released++;
        WorkerResource::$releaseOrder[] = 'worker-dependent';
    }

    public static function reset(): void
    {
        self::$released = 0;
    }
}

final class PerCaseResource
{
    public static int $constructed = 0;

    public static int $released = 0;

    public readonly int $id;

    public function __construct(public readonly WorkerResource $worker)
    {
        self::$constructed++;
        $this->id = self::$constructed;
    }

    public function release(): void
    {
        if ($this->worker->closed) {
            throw new RuntimeException('worker dependency was already closed');
        }

        self::$released++;
        WorkerResource::$releaseOrder[] = 'case';
    }

    public static function reset(): void
    {
        self::$constructed = 0;
        self::$released = 0;
    }
}

final class WorkerNeedsTest
{
    public function __construct(public readonly PerCaseResource $case) {}
}

final class BrokenWorker
{
    public function __construct(public readonly WorkerResource $worker)
    {
        throw new RuntimeException('worker factory failed');
    }
}

final class WorkerCleanupFailing
{
    public function release(): void
    {
        throw new RuntimeException('worker cleanup failed');
    }
}

final class Unknown
{
}

final class Defaulted
{
    public function release(): void {}
}

final class AssertingResource
{
    public function __construct()
    {
        \Kaly\Tests\expect(1)->toBe(1);
    }
}

final class WrongTypeResource
{
}

final class BrokenWorkerOnCleanup
{
    public function __construct(public readonly WorkerCleanupFailing $worker)
    {
        throw new RuntimeException('broken worker factory failed');
    }
}

final class SkippingResource
{
    public function __construct()
    {
        skip('the environment does not support this resource');
    }
}

final class SmokeState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $fixtures = [];
}
