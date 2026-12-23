# Temporal tests

Time is a dependency. Application code should read it through PSR-20's
`Psr\Clock\ClockInterface`; a test can then replace the real clock with
`Kaly\Tests\Resource\TestClock` without changing the service under test.

`TestClock` is frozen between explicit manipulations. A scenario is
deterministic, instantaneous and reproducible: no sleep, wall-clock boundary or
timezone-dependent current time participates in the assertion.

## Installation

`psr/clock` is a Composer suggestion, not a mandatory engine dependency.
Install the interface in projects adopting PSR-20; `TestClock` cannot be used
without it because the class implements that interface:

```sh
composer require psr/clock
```

Kaly Tests and `TestClock` remain development dependencies. The PSR interface
is the application contract: keep it in the regular requirements when
production code exposes `ClockInterface` in its types.

## API

```php
$clock->set(new DateTimeImmutable('2026-01-01T12:00:00Z'));
$clock->advance(new DateInterval('P7D'));
$clock->now();
```

`now()` returns the current frozen `DateTimeImmutable`. `set()` replaces that
instant. `advance()` adds a `DateInterval` using PHP's normal calendar and
timezone semantics. These are the only three public operations; the runner's
own measurements, timeouts and worker scheduling continue to use real time.

## Composition

Register the concrete clock and expose the same instance through the interface
used by the application:

```php
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\TestClock;
use Psr\Clock\ClockInterface;

return ResourceDefinitions::create()
    ->factory(
        TestClock::class,
        static fn (): TestClock => new TestClock(
            new DateTimeImmutable('2026-01-01T12:00:00Z'),
        ),
    )
    ->factory(
        ClockInterface::class,
        static fn (TestClock $clock): ClockInterface => $clock,
    );
```

The application receives `ClockInterface`; the test can manipulate the same
instance through `TestClock`. Keep the default `Scope::Test`: every case gets a
fresh clock at its initial instant, including each dataset case and parallel
worker execution. Do not scope a mutable clock to a worker unless sharing time
across cases is the explicit behavior under test.

## Example

For an invitation service depending on `ClockInterface`:

```php
use App\Invitations\InvitationService;
use Kaly\Tests\Resource\TestClock;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class InvitationTest extends TestCase
{
    public function testInvitationExpiresAfterSevenDays(
        InvitationService $invitations,
        TestClock $clock,
    ): void {
        $invitation = $invitations->create('ada@example.com');

        expect($invitations->findExpired())->toBe([]);

        $clock->advance(new DateInterval('P7D'));

        expect($invitations->accept($invitation->id))->toBeFalse();
    }
}
```

The runnable version is in [`examples/invitations`](../examples/invitations).
Typical uses include expiring sessions and tokens, subscription renewal,
cooldowns and rate limiting, cache TTLs, day/month/hour boundaries and task
scheduling.

`TestClock` does not rewrite PHP's system time functions. Code calling
`new DateTimeImmutable()`, `time()` or `date()` directly still reads real time;
inject `ClockInterface` at the application boundary that owns time-dependent
behavior.
