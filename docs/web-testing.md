# Semantic web testing

Kaly Tests can exercise server-rendered web behavior in the same PHP process as the application: documents, links, forms, redirects, cookies and application state. This is the **Web** level between HTTP contract tests and real-browser tests.

Use it when JavaScript, CSS rendering, layout and browser-computed visibility are irrelevant. Use Playwright or another real browser when browser behavior itself is the subject.

Its supported form semantics are deliberately narrower than HTML and unsupported operations fail explicitly.

## Installation

The web client is optional. Projects testing only PHP libraries do not install its dependencies.

```sh
composer require --dev \
  psr/http-message psr/http-factory psr/http-server-handler \
  nyholm/psr7 \
  "symfony/browser-kit:^7.4 || ^8.0" "symfony/dom-crawler:^7.4 || ^8.0" "symfony/css-selector:^7.4 || ^8.0" \
  "masterminds/html5:^2.8"
```

`nyholm/psr7` is only a convenient PSR-7/PSR-17 implementation. Any correct implementation can be used. The implementation supports Symfony `^7.4 || ^8.0`. Symfony 7.4 preserves installation on PHP 8.3; Symfony 8.x requires PHP 8.4 and is validated by the newer-PHP CI jobs. Kaly Tests keeps PHP 8.3 as its 0.x minimum without making that a 1.0 compatibility promise.

Symfony 7.4's DomCrawler uses `masterminds/html5`. Versions before 2.8 pass `null` as the DOM document qualified name, which PHP 8.3 reports as a deprecation. Kaly Tests treats deprecations as failures, so the optional web installation floors the parser at `^2.8`. This parser floor is only relevant to the optional Symfony 7.4 web-client stack; Symfony 8.x does not use `masterminds/html5` for HTML5 parsing.

## Composition

A web client is an ordinary Test-scoped resource. The application owns its handler, bootstrapping and service replacement.

For a Kaly application, a booted `App` is already the PSR-15 handler. Require the application's ordinary bootstrap, replace external services before boot when necessary, then expose the application and client as resources. This example assumes the conventional `tests/resources.php` location:

```php
use Kaly\Core\App;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Web\WebClient;
use Nyholm\Psr7\Factory\Psr17Factory;

return ResourceDefinitions::create()
    ->factory(
        App::class,
        static function (): App {
            /** @var App $app */
            $app = require dirname(__DIR__) . '/bootstrap.php';

            // Replace the real connection and external services with disposable
            // test dependencies here, before boot.

            try {
                return $app->boot();
            } catch (Throwable $exception) {
                $app->shutdown();

                throw $exception;
            }
        },
        static function (App $app): void {
            $app->shutdown();
        },
    )
    ->factory(Psr17Factory::class, static fn (): Psr17Factory => new Psr17Factory())
    ->factory(
        WebClient::class,
        static fn (App $app, Psr17Factory $factory): WebClient => new WebClient(
            $app,
            $factory,
            $factory,
        ),
    )
    ->tag(WebClient::class, 'web');
```

For another PSR-15 application, keep the same composition shape and pass the application's existing request handler instead of `App`.

The default Test scope gives every case independent cookies, navigation state and documents. Several independent clients may be declared when a scenario needs several users or sessions.

## Request measurement scopes

`MeasuredRequestHandler` is an optional PSR-15 decorator for diagnostics whose scope must match one HTTP request. It has no database, clock or profiler dependency: the test composition owns what is measured.

```php
use Kaly\Tests\Web\MeasuredRequestHandler;
use Kaly\Tests\Web\WebClient;
use Psr\Http\Message\ResponseInterface;
use Throwable;

$measuredHandler = new MeasuredRequestHandler(
    $app,
    open: static fn () => $measurement->open(),
    close: static function (mixed $scope, $request, ?ResponseInterface $response, ?Throwable $failure) use ($measurement): void {
        $measurement->close($scope, $request, $response, $failure);
    },
);

new WebClient($measuredHandler, $factory, $factory);
```

Here `$measurement` stands for a test-owned diagnostic object, not a type supplied by Kaly Tests. The two closures have these contracts:

```php
/** @return mixed Opaque measurement scope */
open(ServerRequestInterface $request): mixed

/** Closes that scope after the application handler, even when it fails. */
close(mixed $scope, ServerRequestInterface $request, ?ResponseInterface $response, ?Throwable $failure): void
```

The close callback runs outside the application handler. It may validate the collected facts with `check()` or another assertion integration; an assertion failure is propagated by `WebClient` as a test assertion rather than being rewritten as a transport error. The callback must release measurement resources before making assertions: if the application handler itself fails, a secondary close failure is suppressed so it cannot mask the application error, and a close that asserts before releasing its scope could leak inconsistent state into the next request. If the handler completes, a close failure becomes the request result because measurement is part of the test contract.

This decorator scopes each real in-process request, including each redirect explicitly followed by the test. It does not instrument a separate HTTP server process; external servers need their own instrumentation and report collection.

## Example

```php
use Kaly\Tests\Web\WebClient;

use function Kaly\Tests\expect;
use function Kaly\Tests\expectResponse;
use function Kaly\Tests\test;

return [
    test('checkout creates an order', function (WebClient $web, OrderRepository $orders): void {
        $web->visit('/checkout')
            ->form('checkout')
            ->submit(['email' => 'ada@example.test']);

        expectResponse($web->response())->toHaveStatus(303);

        $web->followRedirect();

        expectResponse($web->response())->toHaveStatus(200);
        expect($orders->count())->toBe(1);
    }),
];
```

The form object is extracted from the rendered response. The test does not duplicate the action URL, hidden CSRF value, method, default control values or successful control rules.

## Semantic assertions

A semantic web test should prove application behavior without becoming a second, fragile rendering engine. Prefer stable HTML semantics and observable application effects:

| Fragile default | Preferred semantic proof |
| --- | --- |
| `text('main')->toContain('Product saved.')` | Verify the business effect and the feedback channel; reserve exact text for translation or copy contracts |
| `count('.field-error')` | `document()->attribute('input[name="sku"]', 'aria-invalid')` plus the absence of that state on valid fields |
| `formSelector('form.stack')` | `form('login')` when the form has a significant stable native name |
| Ordered comparison of field names | Unordered presence/inventory unless field order is explicitly the contract |
| Manual reconstruction of a valid POST | Submit the rendered form |
| Constructing a client in every application fixture | Register `WebClient` as an ordinary dependent resource |

Text, CSS classes, translation keys and field order remain legitimate assertions when they are precisely the contract under test. For example, an escaping test intentionally inspects output HTML, while a translation test intentionally inspects localized text.

Native browser constraint validation is outside the current form abstraction. Submissions that a browser user could not necessarily perform — missing CSRF controls, malformed constraint-violating input, mass-assignment attempts or replayed POSTs — should remain explicit low-level HTTP contracts through `WebClient::request()` or the application's HTTP test client.

## Architecture and ownership

Symfony BrowserKit already implements a large part of the browser-independent navigation model:

- cookie jar, expiration, domain, path and secure-cookie matching;
- history and redirect state;
- relative URL resolution;
- redirect method conversion or preservation;
- DOM form extraction and choice-control semantics through DomCrawler.

`WebClient` is therefore intentionally thin, but it is not merely a renamed BrowserKit facade. The Kaly Tests layer provides the pieces BrowserKit does not own:

1. an in-process PSR-15/PSR-7 transport;
2. strict response access as PSR-7 for `expectResponse()`;
3. explicit redirects by default;
4. lazy HTML parsing;
5. unambiguous document and form lookup;
6. operational errors for unsupported or misleading form operations;
7. stale document/form invalidation after navigation;
8. correction of GET form query semantics when DomCrawler's framework-oriented behavior differs from a browser.

BrowserKit remains the single owner of cookies, redirects, current URL and navigation state. The Kaly `TestClient` is not stacked underneath it. Applications using Kaly can expose their existing PSR-15 kernel/handler; no Kaly framework dependency is introduced here.

## Documents

`document()` parses the current response only when inspection is requested. The parsed document is reused until the next navigation and then invalidated.

```php
$document = $web->document();

expect($document->count('main'))->toBe(1);
expect($document->attribute('html', 'lang'))->toBe('fr');
expect($document->has('[aria-current="page"]'))->toBeTrue();
expect($document->text('main'))->toBe('Checkout');
```

CSS selectors are an explicit escape hatch. Singular reads (`attribute()`, `text()`, `link()`, form lookup) require exactly one match. Zero matches and ambiguous matches throw `WebException`; they never return the first match silently. An empty element returns an empty string and remains distinct from an absent element.

Documents do not implement browser-computed visibility, layout, CSS or accessibility trees.

## Links

Use an explicit selector targeting one actual link:

```php
$web->followLink('a[href="/checkout"]');
$web->followLink('#continue');
```

There is deliberately no fallback chain trying text, id, name and test attributes until something matches. Translated link text remains valid only when that text is itself the contract.

## Forms

A form is selected by exact HTML `name` or `id`:

```php
$form = $web->form('profile');
$form = $web->formSelector('form[data-operation="profile-update"]');
```

`form()` is deterministic: if distinct forms carry the identifier through `id` and `name`, lookup is ambiguous and fails. `formSelector()` is the explicit CSS escape hatch and also requires exactly one form.

Useful reads:

```php
expect($form->value('email'))->toBe('ada@example.test');
expect($form->attribute('email', 'aria-invalid'))->toBe('true');
expect($form->hasField('password'))->toBeFalse();
expect($form->isDisabled('email'))->toBeFalse();
expect($form->values())->toHaveKey('csrf');
```

Submission derives behavior from the document. One enabled submitter is selected automatically; several enabled submitters require the explicit second argument, and a form with no enabled submitter is rejected rather than masquerading as a user-accessible operation:

```php
// One submitter:
$form->submit(['email' => 'new@example.test']);

// Alternative when several enabled submitters exist; submission invalidates
// this form snapshot, so these are not sequential calls on one $form object:
$form->submit(['title' => 'Draft'], 'deleteAction');
```

The optional submitter argument is an exact `name` or `id` of one enabled submit button or submit/image input associated with the form. Submitter-specific `formaction` and `formmethod` are honored.

Nested control names can be supplied either as leaf names or nested arrays:

```php
// Equivalent alternatives, not sequential calls on one form snapshot:
$form->submit(['form[email]' => 'ada@example.test']);
$form->submit(['form' => ['email' => 'ada@example.test']]);
```

### Supported form semantics

- GET and POST forms;
- missing, empty, relative and absolute actions;
- document base URLs;
- action query strings for POST;
- hidden controls, including CSRF tokens;
- initial values, empty strings and the string `'0'`;
- text-like inputs and textareas;
- disabled controls omitted from submission;
- readonly controls submitted with their initial value but not editable by the test;
- checked and unchecked checkboxes;
- radio groups;
- single and multiple selects, including invalid-choice and disabled-choice rejection;
- nested leaf names such as `form[email]`;
- controls associated through the HTML `form` attribute;
- submitters disabled directly or through a disabled `fieldset`;
- multiple submit buttons through an exact explicit submitter;
- submitter-specific `formaction`, `formmethod` and empty `formenctype` overrides;
- GET action fragments in navigation state, while fragments are never sent in the HTTP request target.

POST form bodies preserve the ordered successful-control shape closely enough for supported controls. Original HTML names are recovered from the document before encoding: `tags[]` produces empty-index pairs such as `tags%5B%5D=a`, while a plain multiple-select `tags` produces repeated plain pairs such as `tags=a&tags=b` and therefore the same last-value PHP parsing as a real browser. PHP-parsed parameters remain available through PSR-7. Names and values are form-url-encoded rather than rebuilt through `http_build_query()` from already parsed PHP arrays.

A disabled option or radio requested explicitly by the test is rejected. An unchanged disabled selected option is omitted from the transport, matching browser control success rules. Browser constraint validation (`required`, `minlength`, input types and related UI blocking) is not implemented.

GET form submission follows browser behavior: successful controls **replace** the query string of the action. DomCrawler merges the original action query instead; Kaly corrects that operation because preserving unrelated parameters would make the test claim browser behavior that a browser does not perform.

### Explicitly unsupported form semantics

These operations throw `WebException` instead of being approximated:

- file inputs and file upload bodies;
- `multipart/form-data` and `text/plain` transport;
- methods other than GET and POST;
- repeated `name[]` controls other than a multiple select;
- duplicate non-radio controls with the same name;
- collisions between plain and nested names such as `settings` plus `settings[enabled]`;
- active-looking controls inside `template` or `inert` subtrees;
- empty `formaction` overrides, until their document-address resolution is implemented deliberately;
- editing a disabled or readonly control;
- setting an unknown field;
- setting a compound control without nested values;
- ambiguous submitters;
- implicit submission when no enabled submitter exists;
- raw structured parameters combined with an explicit raw request body.

Malformed transport contracts remain available through the lower-level `request()` API when exact bytes or headers are the subject.

## Redirects and cookies

Redirects are explicit by default:

```php
expectResponse($web->response())->toHaveStatus(303);
$web->followRedirect();
```

BrowserKit implements the usual conversion to GET for 301/302/303 and preserves method plus request parameters for 307/308. Cookies are owned by BrowserKit's cookie jar and follow domain, path, secure and expiration semantics. This is not a full origin boundary: as in browser cookies, a port difference does not by itself isolate cookies. Cross-origin navigation is nevertheless refused by default because routing an accidental external URL to the same application can create false-positive validation. Applications intentionally using several hosts can pass exact additional origins as the optional fifth `WebClient` constructor argument.

## Assertions and diagnostics

Use ordinary `expect()` and `expectResponse()` assertions. There is no parallel `assertSee()` language. Prefer effects and native semantics over translated incidental text or CSS framework classes:

```php
// Fragile when the message or theme is incidental:
expect($document->has('.alert.alert-success'))->toBeTrue();

// Stronger when creation is the contract:
expectResponse($web->response())->toHaveStatus(303);
expect($orders->count())->toBe(1);
```

Exact text, CSS classes, URLs and direct HTTP requests remain appropriate when they are the actual contract.

`WebException` messages include the operation and relevant URL, form, field or selector. They are operational errors, not assertions.

## Runtime exploration

The same resource works outside permanent tests:

```php
$result = $runtime->invoke(static function (WebClient $web): array {
    return $web->visit('/checkout')->form('checkout')->values();
});
```

No ambient global browser state is required.

## Current limits

This is not a browser. It does not execute JavaScript, render CSS, compute visibility or layout, implement constraint validation, expose a browser accessibility tree or automate input devices. HTML5 parser behavior is inherited from Symfony DomCrawler and the PHP version. Cookie serialization is represented both as PSR-7 cookie parameters and a `Cookie` header; exotic non-scalar or malformed cookie values are outside the supported surface.

The public API and exact packaging may still change after application pilots. The implementation is deliberately framework-independent and uses no runner internals, so extraction into a small standalone package remains possible if that proves more useful than optional distribution inside `lekoala/kaly-tests`.
