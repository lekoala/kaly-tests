<?php

declare(strict_types=1);

use Kaly\Tests\Examples\Invitation;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('an invitation expires at its deadline', function (): void {
        $invitation = new Invitation(
            'inv-1',
            'ada@example.com',
            new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        );

        expect($invitation->isExpiredAt(new DateTimeImmutable('2025-12-31T23:59:59+00:00')))->toBeFalse();
        expect($invitation->isExpiredAt(new DateTimeImmutable('2026-01-01T00:00:00+00:00')))->toBeTrue();
    }),
];
