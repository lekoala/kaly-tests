<?php

declare(strict_types=1);

use Kaly\Tests\Examples\InvitationService;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

$definitions = [];

for ($index = 1; $index <= 16; $index++) {
    $definitions[] = test('accepts invitation ' . $index, function (InvitationService $invitations) use ($index): void {
        $invitation = $invitations->create('user-' . $index . '@example.com');

        expect($invitations->accept($invitation->id))->toBeTrue();
    });
}

return $definitions;
