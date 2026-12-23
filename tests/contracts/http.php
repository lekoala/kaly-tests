<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';

use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Assertion\Assertions;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;

use function Kaly\Tests\expectResponse;

echo 'HTTP contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class FailingReadStream extends Stream
{
    public function getContents(): string
    {
        throw new RuntimeException('Intentional read failure.');
    }
}

function failure(callable $callback): AssertionFailure
{
    try {
        $callback();
    } catch (AssertionFailure $failure) {
        return $failure;
    }

    check(false, 'Expected an assertion failure.');
    exit(1);
}

Assertions::reset();
$response = new Response(302, ['x-test' => 'one, two', 'Location' => '/next'], 'plain body');
expectResponse($response, 'response')
    ->toHaveStatus(302)
    ->toHaveHeader('X-TEST', 'one, two')
    ->toHaveLocation('/next')
    ->notToHaveHeader('x-missing')
    ->toHaveBody('plain body')
    ->toHaveBodyContaining('body');
checkSame(6, Assertions::count(), 'A successful HTTP chain counts exactly one assertion per method.');
expectResponse(new Response(200, ['Location' => '/any'], ''))->toHaveLocation('/any');
check(true, 'A Location assertion does not implicitly require a redirect status.');

$expectedFailureLine = __LINE__ + 2;
try {
    expectResponse($response, 'api response')->toHaveStatus(200);
    check(false, 'The status failure fixture must throw.');
} catch (AssertionFailure $failure) {
    checkSame('Expected response status 200, got 302.', $failure->reason(), 'HTTP failure preserves the untranslated reason.');
    check(str_starts_with($failure->getMessage(), 'api response: '), 'HTTP failure preserves context.');
    checkSame(__FILE__, $failure->callerFile(), 'HTTP failure points at the consumer file.');
    checkSame($expectedFailureLine, $failure->callerLine(), 'HTTP failure preserves the exact consumer line.');
}

$failure = failure(static fn () => expectResponse(new Response(200, [], ''))->toHaveHeader('X-Missing', ''));
check(str_contains($failure->reason(), 'missing'), 'A missing header never matches an empty expected value.');
$failure = failure(static fn () => expectResponse(new Response(200, ['X-Test' => 'a, b'], ''))->toHaveHeader('x-test', 'a'));
check(str_contains($failure->reason(), "got 'a, b'"), 'Header comparison uses the exact PSR-7 header line.');
$failure = failure(static fn () => expectResponse(new Response(200, ['Content-Type' => 'text/plain'], ''))->notToHaveHeader('content-type'));
check(str_contains($failure->reason(), 'absent'), 'notToHaveHeader fails when the header exists case-insensitively.');
Assertions::reset();
failure(static fn () => expectResponse(new Response(200, [], 'x'))->toHaveBody('y'));
checkSame(1, Assertions::count(), 'A failed HTTP expectation still counts as exactly one assertion.');

$json = new Response(200, ['Content-Type' => 'application/json'], '{"outer":{"z":1,"a":[true,null]},"empty":{},"list":[]}');
expectResponse($json)->toHaveJson(['outer' => ['a' => [true, null], 'z' => 1], 'empty' => (object) [], 'list' => []]);
expectResponse(new Response(200, [], '"scalar"'))->toHaveJson('scalar');
expectResponse(new Response(200, [], 'null'))->toHaveJson(null);
expectResponse(new Response(200, [], '{"01":1,"1e0":2}'))->toHaveJson((object) ['1e0' => 2, '01' => 1]);
$failure = failure(static fn () => expectResponse(new Response(200, [], '[1,2]'))->toHaveJson([2,1]));
check(str_contains($failure->reason(), 'Expected JSON response'), 'JSON array order is significant.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{}'))->toHaveJson([]));
check(str_contains($failure->reason(), 'Expected JSON response'), 'An empty JSON object differs from an empty array.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '1'))->toHaveJson(1.0));
check(str_contains($failure->reason(), 'Expected JSON response'), 'JSON scalar types are strict.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{bad'))->toHaveJson(null));
checkSame('Expected response body to contain valid JSON.', $failure->reason(), 'Malformed JSON is an assertion failure.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"id":1}'))->toHaveJson(['id' => 2]));
check(str_contains($failure->reason(), 'got {"id":1}'), 'JSON failures include a useful representation of the received object.');
$recursive = new stdClass();
$recursive->self = $recursive;
$failure = failure(static fn () => expectResponse(new Response(200, [], '{}'))->toHaveJson($recursive));
check(str_contains($failure->reason(), 'recursive object structures'), 'Recursive expected JSON values become bounded assertion failures.');
$shared = new stdClass();
$shared->id = 1;
expectResponse(new Response(200, [], '{"a":{"id":1},"b":{"id":1}}'))->toHaveJson(['a' => $shared, 'b' => $shared]);

$subset = new Response(200, [], '{"id":1,"name":"Bike","extra":true,"nested":{"a":1,"b":2},"list":[{"x":1,"y":2},{"x":3}]}');
expectResponse($subset)->toHaveJsonSubset([
    'id' => 1,
    'nested' => ['a' => 1],
    'list' => [['x' => 1], ['x' => 3]],
]);
Assertions::reset();
expectResponse($subset)->toHaveJsonSubset(['id' => 1]);
checkSame(1, Assertions::count(), 'A successful subset check counts as one assertion.');
expectResponse(new Response(200, [], '{"empty":{},"list":[]}'))->toHaveJsonSubset(['empty' => (object) [], 'list' => []]);
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"empty":{}}'))->toHaveJsonSubset(['empty' => []]));
check(str_contains($failure->reason(), 'JSON list at $.empty'), 'An empty object is not an empty list in a subset.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"id":1}'))->toHaveJsonSubset(['id' => 1.0]));
check(str_contains($failure->reason(), 'JSON value at $.id'), 'Subset scalars are strictly typed.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"id":"1"}'))->toHaveJsonSubset(['id' => 1]));
check(str_contains($failure->reason(), 'JSON value at $.id'), 'Subset integers differ from numeric strings.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"id":1}'))->toHaveJsonSubset(['name' => 'Bike']));
check(str_contains($failure->reason(), 'property $.name'), 'A missing subset property is explicit.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"list":[1,2]}'))->toHaveJsonSubset(['list' => [1]]));
check(str_contains($failure->reason(), 'to have 1 items, got 2'), 'Subset lists are strict in length.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"list":[1,2]}'))->toHaveJsonSubset(['list' => [2,1]]));
check(str_contains($failure->reason(), 'JSON value at $.list.0'), 'Subset lists are strict in order.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"self":{}}'))->toHaveJsonSubset($recursive));
check(str_contains($failure->reason(), 'recursive object structures'), 'Recursive expected JSON subsets become bounded assertion failures.');
$resource = fopen('php://memory', 'rb');
check(is_resource($resource), 'An invalid expected JSON fixture must exist.');
$failure = failure(static fn () => expectResponse(new Response(200, [], '{"bad":1}'))->toHaveJsonSubset(['bad' => $resource]));
check(str_contains($failure->reason(), 'JSON-compatible'), 'A non-JSON expected value is an explicit failure.');

$stream = Stream::create('abcdef');
$stream->seek(3);
expectResponse(new Response(200, [], $stream))->toHaveBody('abcdef');
checkSame(3, $stream->tell(), 'Body assertions preserve a seekable stream position.');
$output = fopen('php://output', 'wb');
check(is_resource($output), 'A non-seekable stream fixture must exist.');
$nonSeekable = Stream::create($output);
$failure = failure(static fn () => expectResponse(new Response(200, [], $nonSeekable))->toHaveBody(''));
check(str_contains($failure->reason(), 'seekable'), 'Non-seekable bodies are explicit assertion failures.');
$resource = fopen('php://memory', 'rb+');
check(is_resource($resource), 'A failing stream fixture must exist.');
fwrite($resource, 'abcdef');
$failingStream = new FailingReadStream($resource);
$failingStream->seek(3);
$failure = failure(static fn () => expectResponse(new Response(200, [], $failingStream))->toHaveBody('abcdef'));
check(str_contains($failure->reason(), 'could not be read'), 'Stream read failures are explicit assertion failures.');
checkSame(3, $failingStream->tell(), 'A failed body read restores the original stream position.');

// Runner integration: ordinary reporting, failure location and parallel execution.
$root = makeTempDir('kaly-http-runner-');
mkdir($root . '/tests');
file_put_contents($root . '/tests/http.test.php', <<<'TEST'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('http response', function (): void {
        $response = new \Nyholm\Psr7\Response(201, ['X-Test' => 'yes', 'Location' => '/created'], 'created');
        \Kaly\Tests\expectResponse($response, 'creation response')
            ->toHaveStatus(201)
            ->toHaveHeader('x-test', 'yes')
            ->toHaveLocation('/created')
            ->toHaveBody('created')
            ->toHaveBodyContaining('eat');
    }),
];
TEST);
file_put_contents($root . '/tests/http-failure.test.php', <<<'TEST'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('http failure', function (): void {
        \Kaly\Tests\expectResponse(new \Nyholm\Psr7\Response(404, [], ''), 'missing response')->toHaveStatus(200);
    }),
];
TEST);
$bin = dirname(__DIR__, 2) . '/bin/kaly-tests';
$run = runProcess([PHP_BINARY, $bin, '--filter=/http response/', '--workers=2', '--json=report.json', '--junit=report.xml'], $root);
checkSame(0, $run['exit'], 'HTTP assertions execute successfully in parallel.');
check(str_contains($run['stdout'], 'assertions: 5'), 'Runner reports exactly five HTTP assertions.');
$report = json_decode((string) file_get_contents($root . '/report.json'), true);
checkSame(5, $report['totals']['assertions'] ?? null, 'JSON reporting preserves HTTP assertion counts.');
check(str_contains((string) file_get_contents($root . '/report.xml'), '<testsuite'), 'JUnit output is written for HTTP assertions.');
$failedRun = runProcess([PHP_BINARY, $bin, '--filter=/http failure/'], $root);
checkSame(1, $failedRun['exit'], 'A failed HTTP expectation fails the run.');
check(str_contains($failedRun['stdout'], 'tests/http-failure.test.php:'), 'Runner failure output preserves the consumer file and line.');
check(str_contains($failedRun['stdout'], 'missing response: Expected response status 200, got 404.'), 'Runner failure output preserves context and reason.');
$largeOutput = runProcess([
    PHP_BINARY,
    '-r',
    'fwrite(STDOUT, str_repeat("o", 1024)); fwrite(STDERR, str_repeat("e", 200000)); fwrite(STDOUT, "done");',
], $root);
checkSame(0, $largeOutput['exit'], 'A process writing both large stdout and stderr completes.');
checkSame(1028, strlen($largeOutput['stdout']), 'Large stdout is captured completely.');
checkSame(200000, strlen($largeOutput['stderr']), 'Large stderr is captured completely without deadlocking stdout.');

// Isolated consumer installation: kaly-tests installs and executes without any PSR-7 package.
$consumer = makeTempDir('kaly-http-consumer-');
file_put_contents($consumer . '/composer.json', json_encode([
    'require' => ['lekoala/kaly-tests' => 'dev-main'],
    'repositories' => [[
        'type' => 'path',
        'url' => dirname(__DIR__, 2),
        'options' => ['symlink' => false, 'versions' => ['lekoala/kaly-tests' => 'dev-main']],
    ]],
], JSON_PRETTY_PRINT));
$composerBinary = getenv('COMPOSER_BINARY');

if (is_string($composerBinary) && $composerBinary !== '') {
    $installCommand = implode(' ', array_map(
        'escapeshellarg',
        [$composerBinary, 'install', '--no-dev', '--no-interaction', '--quiet'],
    ));
} else {
    // Resolve Composer through the host shell when the harness was not itself
    // started through Composer; Windows otherwise cannot execute the bare proxy.
    $installCommand = 'composer install --no-dev --no-interaction --quiet';
}

$install = runProcess($installCommand, $consumer);
checkSame(0, $install['exit'], 'A consumer can install kaly-tests without development dependencies. ' . $install['stderr']);
$installed = json_decode((string) file_get_contents($consumer . '/vendor/composer/installed.json'), true);
$names = array_column($installed['packages'] ?? [], 'name');
check(!in_array('psr/clock', $names, true), 'psr/clock is not installed as a mandatory dependency.');
check(!in_array('psr/http-message', $names, true), 'psr/http-message is not installed as a mandatory dependency.');
check(!in_array('symfony/browser-kit', $names, true), 'symfony/browser-kit is not installed as a mandatory dependency.');
check(!in_array('symfony/dom-crawler', $names, true), 'symfony/dom-crawler is not installed as a mandatory dependency.');
mkdir($consumer . '/tests');
file_put_contents($consumer . '/tests/plain.test.php', <<<'TEST'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('plain consumer', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    }),
];
TEST);
$plain = runProcess([PHP_BINARY, 'vendor/lekoala/kaly-tests/bin/kaly-tests', '--tests=tests'], $consumer);
checkSame(0, $plain['exit'], 'A consumer without PSR-7 can execute ordinary tests.');

completeContractHarness('http');
