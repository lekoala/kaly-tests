<?php

declare(strict_types=1);

use Kaly\Tests\Examples\InvitationService;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('an expired invitation cannot be accepted', function (InvitationService $invitations): void {
        $invitation = $invitations->create(
            'ada@example.com',
            expiresAt: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );

        expect($invitations->accept($invitation->id))->toBeFalse();
    }),

    test('a valid invitation can be accepted only once', function (InvitationService $invitations): void {
        $invitation = $invitations->create(
            'grace@example.com',
            expiresAt: new DateTimeImmutable('2026-02-01T00:00:00+00:00'),
        );

        expect($invitations->accept($invitation->id))->toBeTrue();
        expect($invitations->accept($invitation->id))->toBeFalse();
    }),

    test('each scenario starts with an empty invitation store', function (InvitationService $invitations): void {
        expect($invitations->all())->toBe([]);
    }),
];
