<?php

declare(strict_types=1);

use Kaly\Tests\Resource\TestClock;
use Psr\Clock\ClockInterface;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('TestClock is a frozen PSR-20 clock', function (): void {
        $clock = new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z'));

        expect($clock)->toBeInstanceOf(ClockInterface::class);
        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2026-01-01T12:00:00+00:00');
        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2026-01-01T12:00:00+00:00');
    }),

    test('set replaces the current instant', function (): void {
        $clock = new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $clock->set(new DateTimeImmutable('2027-06-15T08:30:00Z'));

        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2027-06-15T08:30:00+00:00');
    }),

    test('advance moves the frozen instant by an interval', function (): void {
        $clock = new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $clock->advance(new DateInterval('P7D'));
        $clock->advance(new DateInterval('PT2H30M'));

        expect($clock->now()->format('Y-m-d\\TH:i:sP'))->toBe('2026-01-08T14:30:00+00:00');
    }),

    test('TestClock keeps its public surface to the three temporal operations', function (): void {
        $methods = [];

        foreach ((new ReflectionClass(TestClock::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor()) {
                continue;
            }

            $methods[] = $method->getName();
        }

        sort($methods);

        expect($methods)->toBe(['advance', 'now', 'set']);
    }),
];
