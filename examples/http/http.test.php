<?php

declare(strict_types=1);

use Nyholm\Psr7\Response;

use function Kaly\Tests\expectResponse;
use function Kaly\Tests\test;

return [
    test('a PSR-7 response can be verified fluently', function (): void {
        $response = new Response(201, ['Content-Type' => 'application/json', 'Location' => '/posts/1'], '{"id":1,"ok":true}');

        expectResponse($response, 'created post response')
            ->toHaveStatus(201)
            ->toHaveHeader('content-type', 'application/json')
            ->toHaveLocation('/posts/1')
            ->toHaveJson(['id' => 1, 'ok' => true]);
    }),
];
