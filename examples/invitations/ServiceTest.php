<?php

declare(strict_types=1);

use Kaly\Tests\Examples\InvitationService;
use Kaly\Tests\Resource\TestClock;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

final class ServiceTest extends TestCase
{
    public function testAnExpiredInvitationCannotBeAccepted(InvitationService $invitations): void
    {
        $invitation = $invitations->create(
            'ada@example.com',
            expiresAt: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );

        expect($invitations->accept($invitation->id))->toBeFalse();
    }

    public function testInvitationExpiresAfterSevenDays(
        InvitationService $invitations,
        TestClock $clock,
    ): void {
        $invitation = $invitations->create('ada@example.com');

        expect($invitations->findExpired())->toBe([]);

        $clock->advance(new DateInterval('P7D'));

        expect($invitations->accept($invitation->id))->toBeFalse();
    }

    public function testAValidInvitationCanBeAcceptedOnlyOnce(InvitationService $invitations): void
    {
        $invitation = $invitations->create(
            'grace@example.com',
            expiresAt: new DateTimeImmutable('2026-02-01T00:00:00+00:00'),
        );

        expect($invitations->accept($invitation->id))->toBeTrue();
        expect($invitations->accept($invitation->id))->toBeFalse();
    }

    public function testEachScenarioStartsWithAnEmptyInvitationStore(InvitationService $invitations): void
    {
        expect($invitations->all())->toBe([]);
    }
}
