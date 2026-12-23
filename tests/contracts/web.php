<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';

use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Web\MeasuredRequestHandler;
use Kaly\Tests\Web\WebClient;
use Kaly\Tests\Web\WebException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

echo 'Web contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class WebFixtureHandler implements RequestHandlerInterface
{
    /** @var list<array{method: string, host: string, path: string, query: array<string, mixed>, parsed: mixed, cookies: array<string, mixed>, body: string, contentType: string, fragment: string}> */
    public array $records = [];

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $this->records[] = [
            'method' => $request->getMethod(),
            'host' => $uri->getHost(),
            'path' => $uri->getPath(),
            'query' => $request->getQueryParams(),
            'parsed' => $request->getParsedBody(),
            'cookies' => $request->getCookieParams(),
            'body' => (string) $request->getBody(),
            'contentType' => $request->getHeaderLine('content-type'),
            'fragment' => $uri->getFragment(),
        ];

        return match ($uri->getPath()) {
            '/' => new Response(200, ['content-type' => 'text/html'], self::homeHtml()),
            '/save-profile' => $this->saveProfile($request),
            '/profile' => $this->profile($request),
            '/based' => new Response(200, ['content-type' => 'text/html'], '<html><head><base href="/app/"></head><body><form name="based" action="save" method="post"><input name="inside" value="yes"><input type="submit" value="Go"></form><a id="based-link" href="next">next</a></body></html>'),
            '/app/save' => new Response(200, ['content-type' => 'text/html'], '<html><main>based save</main></html>'),
            '/app/next' => new Response(200, ['content-type' => 'text/html'], '<html><main>based next</main></html>'),
            '/search' => new Response(200, ['content-type' => 'text/html'], '<html><body><pre id="echo">' . htmlspecialchars(json_encode($request->getQueryParams()) ?: '') . '</pre></body></html>'),
            '/post-redirect' => new Response(307, ['location' => '/echo'], ''),
            '/echo' => new Response(200, ['content-type' => 'text/html'], '<html><body><pre id="echo">' . htmlspecialchars(json_encode([
                'method' => $request->getMethod(),
                'query' => $request->getQueryParams(),
                'parsed' => $request->getParsedBody(),
                'cookies' => $request->getCookieParams(),
                'body' => (string) $request->getBody(),
                'contentType' => $request->getHeaderLine('content-type'),
            ]) ?: '') . '</pre></body></html>'),
            '/delete' => new Response(200, ['content-type' => 'text/html'], '<html><main>deleted</main></html>'),
            '/choices' => new Response(200, ['content-type' => 'text/html'], self::choicesHtml()),
            '/broken' => throw new RuntimeException('handler failure'),
            '/stream' => new Response(200, ['content-type' => 'text/html'], Stream::create(popen('printf %s "<html><main>streamed</main></html>"', 'r') ?: throw new RuntimeException('stream failure'))),
            default => new Response(404, ['content-type' => 'text/html'], '<html><main>missing</main></html>'),
        };
    }

    private static function choicesHtml(): string
    {
        return <<<'HTML'
<html><body>
<form name="choice" action="/echo" method="post">
    <select name="country" required>
        <option value="" disabled selected>Select a country</option>
        <option value="BE">Belgium</option>
        <option value="FR" disabled>France</option>
    </select>
    <input type="radio" name="planet" value="mercury" disabled checked>
    <input type="radio" name="planet" value="venus">
    <select name="nested[items][]" multiple>
        <option value="x" selected>X</option>
        <option value="y" selected>Y</option>
        <option value="z" disabled>Z</option>
    </select>
    <textarea name="bio">line1
line2</textarea>
    <input type="submit" name="save" value="Save">
</form>
<form name="plain-multiple" action="/echo" method="post">
    <select name="tags" multiple><option value="a" selected>A</option><option value="b" selected>B</option></select>
    <input type="submit" value="Save">
</form>
<form name="collision" action="/echo" method="post">
    <input name="settings" value="default">
    <input name="settings[enabled]" value="1">
    <input type="submit" value="Save">
</form>
<form name="template-submit" action="/echo" method="post">
    <input name="title">
    <template><button type="submit">Save</button></template>
</form>
<form name="inert-control" action="/echo" method="post">
    <div inert><input name="title"></div>
    <input type="submit" value="Save">
</form>
<form name="empty-enctype" action="/echo" method="post" enctype="multipart/form-data">
    <input name="title" value="Draft">
    <button type="submit" formenctype="">Save</button>
</form>
<form name="empty-formaction" action="/echo" method="post">
    <input name="title" value="Draft">
    <button type="submit" formaction="">Empty action</button>
</form>
<form name="legend-actions" action="/echo" method="post">
    <input name="title" value="Draft">
    <fieldset disabled>
        <legend><button type="submit" name="legendAction" value="yes">Legend action</button></legend>
        <button type="submit" name="blockedAction" value="blocked">Blocked</button>
    </fieldset>
    <button type="reset" id="not-form">Reset</button>
</form>
</body></html>
HTML;
    }

    private function saveProfile(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() !== 'POST') {
            return new Response(405, [], '');
        }

        $parsed = $request->getParsedBody();
        if (!is_array($parsed) || ($parsed['csrf'] ?? null) !== 'token-123') {
            return new Response(403, ['content-type' => 'text/html'], '<html><main>csrf</main></html>');
        }

        return new Response(303, [
            'location' => '/profile?saved=1',
            'set-cookie' => 'session=abc; Path=/',
        ], '');
    }

    private function profile(ServerRequestInterface $request): ResponseInterface
    {
        if (($request->getCookieParams()['session'] ?? null) !== 'abc') {
            return new Response(403, ['content-type' => 'text/html'], '<html><main>forbidden</main></html>');
        }

        return new Response(200, ['content-type' => 'text/html'], '<html><main>Profile saved</main></html>');
    }

    private static function homeHtml(): string
    {
        return <<<'HTML'
<html lang="fr">
<body>
<main aria-current="page">Home</main>
<div id="empty"></div>
<span class="duplicate">one</span><span class="duplicate">two</span>
<a id="profile-link" href="profile?from=home">Profil</a>
<form name="profile" id="profile-form" action="save-profile?source=form" method="post">
    <input type="hidden" name="csrf" value="token-123">
    <input name="email" value="old@example.test">
    <input name="zero" value="0">
    <input name="empty" value="">
    <input name="locked" value="secret" disabled>
    <input name="readonly" value="fixed" readonly>
    <input type="checkbox" name="subscribe" value="yes" checked>
    <input type="checkbox" name="beta" value="yes">
    <input type="radio" name="plan" value="free" checked>
    <input type="radio" name="plan" value="pro">
    <select name="color"><option value="red" selected>Red</option><option value="blue">Blue</option></select>
    <select name="tags[]" multiple><option value="a" selected>A</option><option value="b">B</option></select>
    <textarea name="bio">Default bio</textarea>
    <input type="submit" name="save" value="Save">
</form>
<input form="profile-form" name="external" value="outside">
<form name="search" action="/search?existing=1#results" method="get"><input name="q" value="initial"><input type="submit" value="Search"></form>
<form name="duplicate" action="/"></form><form id="duplicate" action="/"></form>
<form name="upload" action="/upload" method="post" enctype="multipart/form-data"><input type="file" name="asset"><input type="submit" value="Upload"></form>
<form name="put" action="/put" method="put"><input name="title"><input type="submit" value="Save"></form>
<form name="repeated" action="/" method="post"><input type="checkbox" name="colors[]" value="red"><input type="submit" value="Save"></form>
<form name="duplicate-text" action="/" method="post"><input name="title" value="one"><input name="title" value="two"><input type="submit" value="Save"></form>
<form name="actions" action="/default" method="post">
    <input name="title" value="Draft">
    <button type="submit" name="saveAction" value="save">Save</button>
    <button type="submit" name="deleteAction" value="delete" formaction="/delete" formmethod="post">Delete</button>
    <button type="reset" id="not-form">Reset</button>
</form>
<form name="fieldset-actions" action="/default" method="post">
    <input name="title" value="Draft">
    <fieldset disabled><button type="submit" name="blockedAction" value="blocked">Blocked</button></fieldset>
    <button type="submit" name="allowedAction" value="allowed">Allowed</button>
</form>
</body>
</html>
HTML;
    }
}

function webFailure(callable $callback): WebException
{
    try {
        $callback();
    } catch (WebException $exception) {
        return $exception;
    }

    check(false, 'Expected a web exception.');
    exit(1);
}

function createWebFixture(array $allowedOrigins = []): array
{
    $handler = new WebFixtureHandler();
    $factory = new Psr17Factory();

    return [$handler, new WebClient($handler, $factory, $factory, [], $allowedOrigins)];
}

foreach (['response', 'currentUrl', 'document'] as $propertyName) {
    $property = new ReflectionProperty(WebClient::class, $propertyName);
    check($property->isPublic(), 'WebClient::$' . $propertyName . ' is public.');
    check($property->hasHooks(), 'WebClient::$' . $propertyName . ' is a hooked property.');
    check($property->isVirtual(), 'WebClient::$' . $propertyName . ' is computed rather than stored independently.');
}

[$handler, $web] = createWebFixture();
$web->visit('/');
checkSame(200, $web->response->getStatusCode(), 'A PSR-15 response is exposed without a server or socket.');
checkSame('http://localhost/', $web->currentUrl, 'BrowserKit resolves the initial relative URL.');
checkSame(1, count($handler->records), 'The application handler executes inside the test process.');
checkSame('localhost', $handler->records[0]['host'], 'The in-process request carries the resolved host.');

$document = $web->document;
checkSame(1, $document->count('main'), 'Document counts use exact CSS selector results.');
check($document->has('[aria-current="page"]'), 'Document inspection reads semantic state.');
checkSame('fr', $document->attribute('html', 'lang'), 'Document attributes are readable.');
checkSame('', $document->text('#empty'), 'An empty element remains distinct from an absent element.');
$failure = webFailure(static fn () => $document->text('#missing'));
check(str_contains($failure->getMessage(), 'matched no element'), 'An absent singular element is explicit.');
$failure = webFailure(static fn () => $document->text('.duplicate'));
check(str_contains($failure->getMessage(), 'exactly one'), 'An ambiguous singular read is explicit.');

$form = $web->form('profile');
$values = $form->values();
checkSame('token-123', $values['csrf'] ?? null, 'Hidden default values come from the rendered form.');
checkSame('0', $values['zero'] ?? null, 'Zero string values are preserved.');
checkSame('', $values['empty'] ?? null, 'Empty string values are preserved.');
checkSame('yes', $values['subscribe'] ?? null, 'Checked checkboxes are included.');
check(!isset($values['beta']), 'Unchecked checkboxes are absent.');
checkSame('free', $values['plan'] ?? null, 'Radio groups expose their checked value.');
checkSame('red', $values['color'] ?? null, 'Single selects expose their selected value.');
checkSame(['a'], $values['tags'] ?? null, 'Multiple selects expose selected values.');
checkSame('Default bio', $values['bio'] ?? null, 'Textarea contents are initial values.');
check(!isset($values['locked']), 'Disabled controls are not submitted by default.');
checkSame('fixed', $values['readonly'] ?? null, 'Readonly controls keep their submitted initial value.');
checkSame('outside', $values['external'] ?? null, 'Controls associated through the HTML form attribute are included.');

$failure = webFailure(static fn () => $form->submit(['missing' => 'x']));
check(str_contains($failure->getMessage(), 'does not exist'), 'Unknown form fields are explicit.');
$failure = webFailure(static fn () => $form->submit(['locked' => 'changed']));
check(str_contains($failure->getMessage(), 'disabled'), 'A disabled control cannot be made submittable by a test value.');
$failure = webFailure(static fn () => $form->submit(['readonly' => 'changed']));
check(str_contains($failure->getMessage(), 'readonly'), 'A readonly control cannot be edited by the semantic form API.');
$failure = webFailure(static fn () => $form->submit(['color' => 'green']));
check(str_contains($failure->getMessage(), 'cannot take'), 'Invalid select choices are rejected by the underlying HTML form model.');
$failure = webFailure(static fn () => $web->form('missing-form'));
check(str_contains($failure->getMessage(), 'matched no element'), 'Unknown form identifiers are explicit.');
$failure = webFailure(static fn () => $web->form('duplicate'));
check(str_contains($failure->getMessage(), 'exactly one'), 'Ambiguous id/name form identifiers are explicit.');
$failure = webFailure(static fn () => $web->form('upload')->submit());
check(str_contains($failure->getMessage(), 'multipart'), 'Multipart forms are rejected rather than approximated.');
$failure = webFailure(static fn () => $web->form('put')->submit());
check(str_contains($failure->getMessage(), 'GET and POST'), 'Non-HTML form methods are rejected explicitly.');
$failure = webFailure(static fn () => $web->form('repeated')->submit());
check(str_contains($failure->getMessage(), 'repeated [] controls'), 'Repeated array controls other than multiple selects are rejected explicitly.');
$failure = webFailure(static fn () => $web->form('duplicate-text')->submit());
check(str_contains($failure->getMessage(), 'appears several times'), 'Duplicate non-radio controls are rejected rather than silently overwritten.');
$failure = webFailure(static fn () => $web->form('duplicate')->submit());
check(str_contains($failure->getMessage(), 'Ambiguous') || str_contains($failure->getMessage(), 'exactly one'), 'Ambiguous forms fail before submitter resolution.');
checkSame(null, $form->attribute('email', 'aria-invalid'), 'Missing field attributes remain distinct from empty values through the form accessor.');
checkSame('email', $form->attribute('email', 'name'), 'Form field attributes can be inspected without rebuilding a CSS selector.');

$staleDocument = $web->document;
$staleForm = $web->form('profile');
$form->submit([
    'email' => 'new@example.test',
    'zero' => '0',
    'empty' => '',
    'subscribe' => false,
    'plan' => 'pro',
    'color' => 'blue',
    'tags' => ['b'],
]);
checkSame(303, $web->response->getStatusCode(), 'Redirects remain explicit by default.');
checkSame('/profile?saved=1', $web->response->getHeaderLine('location'), 'The original redirect response remains inspectable.');
$submitted = $handler->records[1];
checkSame('POST', $submitted['method'], 'The form method comes from the rendered document.');
checkSame('/save-profile', $submitted['path'], 'The form action comes from the rendered document.');
checkSame(['source' => 'form'], $submitted['query'], 'The form action query string is preserved.');
check(is_array($submitted['parsed']), 'POST form parameters are exposed as a parsed body.');
$parsed = $submitted['parsed'];
checkSame('token-123', $parsed['csrf'] ?? null, 'CSRF hidden input submission does not need extraction helpers.');
checkSame('new@example.test', $parsed['email'] ?? null, 'Supplied values override defaults.');
checkSame('0', $parsed['zero'] ?? null, 'Zero survives form submission.');
checkSame('', $parsed['empty'] ?? null, 'Empty strings survive form submission.');
check(!isset($parsed['locked']), 'Disabled controls are not submitted.');
checkSame('fixed', $parsed['readonly'] ?? null, 'Readonly initial values are still submitted.');
checkSame('outside', $parsed['external'] ?? null, 'Associated external controls are submitted.');
check(!isset($parsed['subscribe']), 'An unchecked checkbox is omitted.');
check(!isset($parsed['beta']), 'An initially unchecked checkbox remains omitted.');
checkSame('pro', $parsed['plan'] ?? null, 'Radio group submission uses the selected value.');
checkSame('blue', $parsed['color'] ?? null, 'Select submission uses the selected value.');
checkSame(['b'], $parsed['tags'] ?? null, 'Multiple select submission uses selected values.');
checkSame('Save', $parsed['save'] ?? null, 'A single eligible submitter is selected automatically and contributes its value.');
checkSame('application/x-www-form-urlencoded', $submitted['contentType'], 'POST forms use urlencoded transport.');
check(str_contains($submitted['body'], 'csrf=token-123'), 'The wire body contains the hidden default value.');
check(str_contains($submitted['body'], 'tags%5B%5D=b'), 'The wire body preserves multiple-select empty-index semantics.');
check(!str_contains($submitted['body'], 'tags%5B0%5D='), 'The wire body is not lossily rebuilt with numeric multiple-select indexes.');


$failure = webFailure(static fn () => $staleDocument->count('main'));
check(str_contains($failure->getMessage(), 'stale'), 'A document snapshot cannot be reused after navigation.');
$failure = webFailure(static fn () => $staleForm->submit([]));
check(str_contains($failure->getMessage(), 'stale'), 'A form cannot be submitted after later navigation.');

$web->followRedirect();
checkSame(200, $web->response->getStatusCode(), 'Explicit redirect navigation reaches its target.');
checkSame('Profile saved', $web->document->text('main'), 'The redirected document is parsed freshly.');
checkSame('abc', $handler->records[2]['cookies']['session'] ?? null, 'Session cookies are owned by BrowserKit and sent on later same-origin requests.');
checkSame('GET', $handler->records[2]['method'], 'A 303 redirect converts the follow-up request to GET.');
checkSame([], $handler->records[2]['parsed'] ?? [], 'A 303 redirect does not resubmit the form body.');

[$linkHandler, $linkWeb] = createWebFixture();
$linkWeb->visit('/')->followLink('#profile-link');
checkSame(403, $linkWeb->response->getStatusCode(), 'Explicit CSS link navigation follows the actual anchor.');
checkSame('/profile', $linkHandler->records[1]['path'], 'The link href is used without text heuristics.');
checkSame(['from' => 'home'], $linkHandler->records[1]['query'], 'Relative links preserve their query string.');

[$getHandler, $getWeb] = createWebFixture();
$getWeb->visit('/')->form('search')->submit(['q' => 'semantic web']);
$search = $getHandler->records[1];
checkSame('GET', $search['method'], 'GET forms keep their method.');
checkSame('/search', $search['path'], 'GET forms use their rendered action.');
check(!isset($search['query']['existing']), 'GET form submission replaces the action query like a real browser.');
checkSame('semantic web', $search['query']['q'] ?? null, 'GET form controls become query parameters.');
checkSame('', $search['body'], 'GET forms do not receive a form body.');
check(str_contains($getWeb->currentUrl, '#results'), 'GET form submission preserves the action fragment while replacing its query.');
checkSame('', $search['fragment'], 'The action fragment is not sent in the HTTP request target.');

[$redirectHandler, $redirectWeb] = createWebFixture();
$redirectWeb->request('POST', '/post-redirect', ['x' => '1']);
checkSame(307, $redirectWeb->response->getStatusCode(), 'A method-preserving redirect is initially explicit.');
$redirectWeb->followRedirect();
$redirected = $redirectHandler->records[1];
checkSame('POST', $redirected['method'], 'BrowserKit preserves the method for a 307 redirect.');
checkSame(['x' => '1'], $redirected['parsed'], 'BrowserKit preserves urlencoded parameters for a 307 redirect.');

$failure = webFailure(static fn () => $web->visit('http://external.test/echo'));
check(str_contains($failure->getMessage(), 'Cross-origin'), 'Cross-origin navigation is refused by default.');
$failure = webFailure(static fn () => $web->response);
check(str_contains($failure->getMessage(), 'did not complete'), 'A failed navigation does not leave a valid-looking stale response.');

[$externalHandler, $externalWeb] = createWebFixture(['http://external.test']);
$externalWeb->visit('/');
$externalWeb->visit('http://external.test/echo');
$external = $externalHandler->records[count($externalHandler->records) - 1];
checkSame('external.test', $external['host'], 'Explicitly allowed origins remain inside the in-process handler and never open a network connection.');
check(!isset($external['cookies']['session']), 'BrowserKit cookie ownership prevents localhost cookies crossing origins.');

[$rawHandler, $rawWeb] = createWebFixture();
$rawWeb->request('POST', '/echo', [], 'raw-body');
$raw = $rawHandler->records[0];
checkSame('raw-body', $raw['body'], 'The lower-level HTTP API keeps malformed or exact body contracts available.');
checkSame('', $raw['contentType'], 'Raw lower-level requests do not silently gain a form content type.');

[$actionHandler, $actionWeb] = createWebFixture();
$actionWeb->visit('/');
$failure = webFailure(static fn () => $actionWeb->form('actions')->submit(['title' => 'Updated']));
check(str_contains($failure->getMessage(), 'choose one explicitly'), 'Several eligible submitters require an explicit choice.');
$actionWeb->form('actions')->submit(['title' => 'Updated'], 'deleteAction');
$last = $actionHandler->records[1];
checkSame('/delete', $last['path'], 'A submitter-specific formaction is honored.');
checkSame('delete', ($last['parsed']['deleteAction'] ?? null), 'A named submitter contributes its value.');
checkSame('Updated', ($last['parsed']['title'] ?? null), 'Submitter-specific submission keeps ordinary controls.');
[$fieldsetHandler, $fieldsetWeb] = createWebFixture();
$fieldsetWeb->visit('/');
$failure = webFailure(static fn () => $fieldsetWeb->form('fieldset-actions')->submit([], 'blockedAction'));
check(str_contains($failure->getMessage(), 'disabled'), 'A submitter inside a disabled fieldset cannot be used.');
$fieldsetWeb->form('fieldset-actions')->submit(['title' => 'Fieldset']);
checkSame('allowed', $fieldsetHandler->records[1]['parsed']['allowedAction'] ?? null, 'A single eligible submitter outside a disabled fieldset is selected automatically.');

[$baseHandler, $baseWeb] = createWebFixture();
$baseWeb->visit('/based')->form('based')->submit();
checkSame('/app/save', $baseHandler->records[1]['path'], 'Document base URLs resolve relative form actions.');
$baseWeb->visit('/based')->followLink('#based-link');
checkSame('/app/next', $baseHandler->records[3]['path'], 'Document base URLs resolve relative links.');


// Focused regressions for choice editability, original field names and inactive controls.
[$choiceHandler, $choiceWeb] = createWebFixture();
$choiceWeb->visit('/choices');
$choiceForm = $choiceWeb->form('choice');
$failure = webFailure(static fn () => $choiceForm->submit(['country' => 'FR', 'planet' => 'venus']));
check(str_contains($failure->getMessage(), 'disabled'), 'A disabled select option cannot be selected by a test value.');
$failure = webFailure(static fn () => $choiceForm->submit(['country' => 'BE', 'planet' => 'mercury']));
check(str_contains($failure->getMessage(), 'disabled'), 'A disabled radio choice cannot be selected by a test value.');
$failure = webFailure(static fn () => $choiceForm->submit(['country' => 'BE', 'planet' => 'venus', 'nested[items]' => ['z']]));
check(str_contains($failure->getMessage(), 'disabled'), 'A disabled nested multiple-select choice cannot be selected by a canonical field name.');
[$initialChoiceHandler, $initialChoiceWeb] = createWebFixture();
$initialChoiceWeb->visit('/choices')->form('choice')->submit([]);
$initialSubmission = $initialChoiceHandler->records[count($initialChoiceHandler->records) - 1];
check(!isset($initialSubmission['parsed']['country']), 'An unchanged disabled placeholder is omitted like browser form transport.');
check(!isset($initialSubmission['parsed']['planet']), 'A checked but disabled radio control is omitted.');
$choiceForm->submit(['country' => 'BE', 'planet' => 'venus']);
$choiceSubmission = $choiceHandler->records[count($choiceHandler->records) - 1];
checkSame('BE', $choiceSubmission['parsed']['country'] ?? null, 'An enabled select control with a disabled placeholder accepts an enabled choice.');
checkSame('venus', $choiceSubmission['parsed']['planet'] ?? null, 'A mixed disabled/enabled radio group remains usable.');
check(str_contains($choiceSubmission['body'], 'nested%5Bitems%5D%5B%5D=x'), 'Nested multiple-select encoding preserves the original empty-index control name.');
check(!str_contains($choiceSubmission['body'], 'nested%5Bitems%5D%5B0%5D='), 'Nested multiple-select encoding is not rebuilt as numeric PHP indexes.');
check(str_contains($choiceSubmission['body'], 'bio=line1%0D%0Aline2'), 'Textarea wire values use browser CRLF newline normalization.');

[$shapeHandler, $shapeWeb] = createWebFixture();
$shapeWeb->visit('/choices');
$failure = webFailure(static fn () => $shapeWeb->form('collision')->submit());
check(str_contains($failure->getMessage(), 'collides'), 'Scalar and nested control-name collisions are rejected before DomCrawler can lose information.');
$failure = webFailure(static fn () => $shapeWeb->form('template-submit')->submit());
check(str_contains($failure->getMessage(), 'no enabled submitter') || str_contains($failure->getMessage(), 'template'), 'A submitter inside a template is not considered user-accessible.');
$failure = webFailure(static fn () => $shapeWeb->form('inert-control')->submit());
check(str_contains($failure->getMessage(), 'inert'), 'Controls inside an inert subtree are rejected explicitly.');
[$plainHandler, $plainWeb] = createWebFixture();
$plainWeb->visit('/choices')->form('plain-multiple')->submit();
$plainSubmission = $plainHandler->records[count($plainHandler->records) - 1];
check(str_contains($plainSubmission['body'], 'tags=a&tags=b'), 'A plain-name multiple select keeps browser repeated-pair wire semantics.');
checkSame('b', $plainSubmission['parsed']['tags'] ?? null, 'PHP parsing of a plain-name multiple select exposes the same last-value result as a browser request.');
[$enctypeHandler, $enctypeWeb] = createWebFixture();
$enctypeWeb->visit('/choices')->form('empty-enctype')->submit();
$enctypeSubmission = $enctypeHandler->records[count($enctypeHandler->records) - 1];
checkSame('application/x-www-form-urlencoded', $enctypeSubmission['contentType'], 'An empty submitter formenctype override selects urlencoded transport.');
$failure = webFailure(static fn () => (createWebFixture()[1])->visit('/choices')->form('empty-formaction')->submit());
check(str_contains($failure->getMessage(), 'empty formaction'), 'An empty formaction override is rejected instead of falling back incorrectly to the form action.');
[$legendHandler, $legendWeb] = createWebFixture();
$legendWeb->visit('/choices');
$failure = webFailure(static fn () => $legendWeb->formSelector('#not-form'));
check(str_contains($failure->getMessage(), 'form element'), 'formSelector() rejects a unique non-form element even when DomCrawler could derive a form from it.');
$legendWeb->form('legend-actions')->submit();
checkSame('yes', $legendHandler->records[count($legendHandler->records) - 1]['parsed']['legendAction'] ?? null, 'A submitter in the first legend of a disabled fieldset remains activatable.');

// Low-level structured GET parameters are normalized before BrowserKit records the URL.
[$queryHandler, $queryWeb] = createWebFixture();
$queryWeb->request('GET', '/search?lang=fr', ['q' => 'example']);
checkSame('example', $queryHandler->records[0]['query']['q'] ?? null, 'Structured GET parameters reach the PSR-15 handler.');
check(str_contains($queryWeb->currentUrl, 'q=example'), 'BrowserKit navigation state contains the normalized structured query.');

// A failed navigation cannot resurrect an earlier redirect destination.
[$redirectFailureHandler, $redirectFailureWeb] = createWebFixture();
$redirectFailureWeb->request('POST', '/post-redirect', ['x' => '1']);
$countBeforeFailure = count($redirectFailureHandler->records);
$failure = webFailure(static fn () => $redirectFailureWeb->visit('/broken'));
check(str_contains($failure->getMessage(), 'handler failure'), 'Application handler failures surface as web operation failures.');
$countAfterFailure = count($redirectFailureHandler->records);
$failure = webFailure(static fn () => $redirectFailureWeb->followRedirect());
check(str_contains($failure->getMessage(), 'No current web response'), 'A redirect cannot be followed after failed navigation.');
checkSame($countAfterFailure, count($redirectFailureHandler->records), 'Following a redirect after failure does not dispatch the previous destination.');

// Non-seekable response bodies are buffered once and exposed as a seekable PSR-7 response.
[$streamHandler, $streamWeb] = createWebFixture();
$streamWeb->visit('/stream');
checkSame('streamed', $streamWeb->document->text('main'), 'A non-seekable response body remains available to document parsing.');
checkSame('streamed', strip_tags((string) $streamWeb->response->getBody()), 'A non-seekable response is replaced by a readable buffered response.');

// Request measurements open and close outside the application handler, once per in-process HTTP request.
[$measurementHandler] = createWebFixture();
$measurements = [];
$measuredHandler = new MeasuredRequestHandler(
    $measurementHandler,
    open: static function (ServerRequestInterface $request) use (&$measurements): string {
        $measurements[] = ['open', $request->getUri()->getPath()];

        return $request->getUri()->getPath();
    },
    close: static function (mixed $scope, ServerRequestInterface $request, ?ResponseInterface $response, ?Throwable $failure) use (&$measurements, $measurementHandler): void {
        $measurements[] = [
            'close',
            $scope,
            count($measurementHandler->records),
            $response?->getStatusCode(),
            $failure?->getMessage(),
        ];
    },
);
$factory = new Psr17Factory();
$measuredWeb = new WebClient($measuredHandler, $factory, $factory);
$measuredWeb->visit('/');
checkSame([
    ['open', '/'],
    ['close', '/', 1, 200, null],
], $measurements, 'A measured request closes only after the application handler produced its response.');
$measuredWeb->request('POST', '/post-redirect', ['x' => '1']);
$measuredWeb->followRedirect();
$measuredPaths = [];
foreach ($measurements as $measurement) {
    if ($measurement[0] === 'open') {
        $measuredPaths[] = $measurement[1];
    }
}
checkSame(['/', '/post-redirect', '/echo'], $measuredPaths, 'Each explicit redirect follow-up receives its own measurement scope.');
checkSame(6, count($measurements), 'Every measured request is opened and closed exactly once.');

[$assertionMeasurementHandler] = createWebFixture();
$assertionMeasuredWeb = new WebClient(
    new MeasuredRequestHandler(
        $assertionMeasurementHandler,
        open: static fn (): null => null,
        close: static function (): void {
            throw new AssertionFailure('measurement budget exceeded');
        },
    ),
    $factory,
    $factory,
);
try {
    $assertionMeasuredWeb->visit('/');
    check(false, 'A measurement assertion must fail the navigation.');
} catch (AssertionFailure $assertionFailure) {
    checkSame('measurement budget exceeded', $assertionFailure->getMessage(), 'Measurement assertions propagate as test assertions instead of transport errors.');
}

[$brokenMeasurementHandler] = createWebFixture();
$brokenCloseArguments = null;
$brokenMeasuredWeb = new WebClient(
    new MeasuredRequestHandler(
        $brokenMeasurementHandler,
        open: static fn (): null => null,
        close: static function (mixed $scope, ServerRequestInterface $request, ?ResponseInterface $response, ?Throwable $failure) use (&$brokenCloseArguments): void {
            $brokenCloseArguments = [$response, $failure?->getMessage()];

            throw new RuntimeException('measurement close failed');
        },
    ),
    $factory,
    $factory,
);
$failure = webFailure(static fn () => $brokenMeasuredWeb->visit('/broken'));
check(str_contains($failure->getMessage(), 'handler failure'), 'An application failure remains primary when measurement closing also fails.');
check(!str_contains($failure->getMessage(), 'measurement close failed'), 'A secondary measurement close failure does not mask the application failure.');
checkSame([null, 'handler failure'], $brokenCloseArguments, 'Measurement closing receives the original application failure outside the handler.');

// Runner integration: the web client is an ordinary typed resource, including parallel workers.
$root = makeTempDir('kaly-web-runner-');
mkdir($root . '/tests');
putFile($root, 'tests/resources.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Web\WebClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RunnerWebHandler implements RequestHandlerInterface
{
    public int $requests = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->requests++;

        if ($request->getUri()->getPath() === '/') {
            return new Response(200, ['content-type' => 'text/html'], '<form name="login" method="post" action="/login"><input type="hidden" name="csrf" value="yes"><input name="email"><input type="submit" value="Login"></form>');
        }

        return new Response(303, ['location' => '/done'], '');
    }
}

return ResourceDefinitions::create()
    ->factory(RunnerWebHandler::class, static fn (): RunnerWebHandler => new RunnerWebHandler())
    ->factory(Psr17Factory::class, static fn (): Psr17Factory => new Psr17Factory())
    ->factory(
        WebClient::class,
        static fn (RunnerWebHandler $handler, Psr17Factory $factory): WebClient => new WebClient($handler, $factory, $factory),
    )
    ->tag(WebClient::class, 'web');
PHP);
putFile($root, 'tests/web.test.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Web\WebClient;

use function Kaly\Tests\expect;
use function Kaly\Tests\expectResponse;
use function Kaly\Tests\test;

return [
    test('web resource submits the rendered form', function (WebClient $web, RunnerWebHandler $handler): void {
        $web->visit('/')->form('login')->submit(['email' => 'ada@example.test']);

        expectResponse($web->response)->toHaveStatus(303);
        expect($handler->requests)->toBe(2);
    }),
    test('web resources are isolated per test', function (WebClient $web, RunnerWebHandler $handler): void {
        expect($handler->requests)->toBe(0);
        $web->visit('/');
        expectResponse($web->response)->toHaveStatus(200);
        expect($handler->requests)->toBe(1);
    }),
];
PHP);
$bin = dirname(__DIR__, 2) . '/bin/kaly-tests';
$run = runProcess([PHP_BINARY, $bin, '--tests=tests', '--workers=2', '--json=report.json'], $root);
checkSame(0, $run['exit'], 'Web resources execute through the ordinary runner in parallel. ' . $run['stderr'] . $run['stdout']);
$report = readJson($root . '/report.json');
checkSame(2, count($report['tests'] ?? []), 'Both web resource tests execute.');
checkSame(5, $report['totals']['assertions'] ?? null, 'Web runner assertions keep exact accounting.');

completeContractHarness('web');
