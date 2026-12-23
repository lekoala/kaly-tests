<?php

declare(strict_types=1);

use Kaly\Tests\Examples\FakeDatabase;
use Kaly\Tests\Examples\PriceCalculator;
use Kaly\Tests\Examples\Renderer;
use Kaly\Tests\Examples\TempDirectory;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\TestClock;

return ResourceDefinitions::create()
    ->factory(PriceCalculator::class, static fn (): PriceCalculator => new PriceCalculator())
    ->factory(
        TestClock::class,
        static fn (): TestClock => new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
    )
    ->factory(
        TempDirectory::class,
        static fn (): TempDirectory => new TempDirectory(),
        static fn (TempDirectory $directory) => $directory->remove(),
    )
    ->factory(Renderer::class, static fn (): Renderer => new Renderer())
    ->factory(FakeDatabase::class, static fn (): FakeDatabase => new FakeDatabase())
    ->tag(FakeDatabase::class, 'database');
