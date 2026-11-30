<?php

declare(strict_types=1);

use Kaly\Tests\Examples\InvitationService;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Runtime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var ResourceDefinitions $resources */
$resources = require dirname(__DIR__) . '/invitations/resources.php';

$runtime = new Runtime($resources);

/** @var list<Kaly\Tests\Examples\Invitation> $expired */
$expired = $runtime->invoke(static function (InvitationService $invitations): array {
    $invitations->create(
        'ada@example.com',
        expiresAt: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
    );

    return $invitations->findExpired();
});

foreach ($expired as $invitation) {
    echo $invitation->id . ' ' . $invitation->email . PHP_EOL;
}
