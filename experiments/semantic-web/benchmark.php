<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Tests\Web\WebClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class BenchHandler implements RequestHandlerInterface
{
    private readonly string $html;

    public function __construct()
    {
        $this->html = '<html><body><main>x</main><form name="f" method="post" action="/save"><input type="hidden" name="csrf" value="x"><input name="email" value="a@b"><input type="submit" name="send" value="Save"></form>'
            . str_repeat('<p>content</p>', 100)
            . '</body></html>';
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['content-type' => 'text/html'], $this->html);
    }
}

function bench(string $label, int $iterations, callable $operation): void
{
    for ($i = 0; $i < 20; $i++) {
        $operation();
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $operation();
    }
    $ms = (hrtime(true) - $start) / 1e6 / $iterations;

    echo $label, ': ', number_format($ms, 4), " ms/op\n";
}

$factory = new Psr17Factory();
$handler = new BenchHandler();

bench('direct PSR-15 dispatch', 500, static function () use ($handler, $factory): void {
    $handler->handle($factory->createServerRequest('GET', 'http://localhost/'));
});
bench('web visit, no document', 500, static function () use ($handler, $factory): void {
    (new WebClient($handler, $factory, $factory))->visit('/');
});
bench('web visit + document read', 500, static function () use ($handler, $factory): void {
    (new WebClient($handler, $factory, $factory))->visit('/')->document->text('main');
});
bench('web form extraction only', 500, static function () use ($handler, $factory): void {
    (new WebClient($handler, $factory, $factory))->visit('/')->form('f')->values();
});
bench('web form round trip', 500, static function () use ($handler, $factory): void {
    (new WebClient($handler, $factory, $factory))->visit('/')->form('f')->submit(['email' => 'x@y']);
});
