<?php

declare(strict_types=1);

use Kaly\Tests\Examples\Clock;
use Kaly\Tests\Examples\FixedClock;
use Kaly\Tests\Examples\InvitationRepository;
use Kaly\Tests\Examples\InvitationService;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\Scope;

return ResourceDefinitions::create()
    ->factory(
        Clock::class,
        static fn (): Clock => new FixedClock(new DateTimeImmutable('2026-01-02T12:00:00+00:00')),
        scope: Scope::Worker,
    )
    ->factory(
        InvitationRepository::class,
        static fn (): InvitationRepository => new InvitationRepository(),
    )
    ->factory(
        InvitationService::class,
        static fn (InvitationRepository $repository, Clock $clock): InvitationService => new InvitationService(
            $repository,
            $clock,
        ),
    );
