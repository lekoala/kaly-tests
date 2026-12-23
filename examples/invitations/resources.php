<?php

declare(strict_types=1);

use Kaly\Tests\Examples\InvitationRepository;
use Kaly\Tests\Examples\InvitationService;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\TestClock;
use Psr\Clock\ClockInterface;

return ResourceDefinitions::create()
    ->factory(
        TestClock::class,
        static fn (): TestClock => new TestClock(new DateTimeImmutable('2026-01-01T12:00:00Z')),
    )
    ->factory(
        ClockInterface::class,
        static fn (TestClock $clock): ClockInterface => $clock,
    )
    ->factory(
        InvitationRepository::class,
        static fn (): InvitationRepository => new InvitationRepository(),
    )
    ->factory(
        InvitationService::class,
        static fn (InvitationRepository $repository, ClockInterface $clock): InvitationService => new InvitationService(
            $repository,
            $clock,
        ),
    );
