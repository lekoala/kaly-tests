<?php

declare(strict_types=1);

use Kaly\Tests\Examples\Renderer;
use Kaly\Tests\Examples\UserView;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Runtime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var ResourceDefinitions $resources */
$resources = require __DIR__ . '/resources.php';

$runtime = new Runtime($resources);

/** @var string $html */
$html = $runtime->invoke(static function (Renderer $view): string {
    return $view->render('users/list', [
        'users' => [
            new UserView('Alice'),
            new UserView('Bob'),
        ],
    ]);
});

echo $html;
