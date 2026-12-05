# Semantic web testing (experimental)

Kaly Tests can exercise server-rendered web behavior in the same PHP process as the application: documents, links, forms, redirects, cookies and application state. This is the **Web** level between HTTP contract tests and real-browser tests.

Use it when JavaScript, CSS rendering, layout and browser-computed visibility are irrelevant. Use Playwright or another real browser when browser behavior itself is the subject.

The API is experimental. Its supported form semantics are deliberately narrower than HTML and unsupported operations fail explicitly.

## Installation

The web client is optional. Projects testing only PHP libraries do not install its dependencies.

```sh
composer require --dev \
  psr/http-message psr/http-factory psr/http-server-handler \
  nyholm/psr7 \
  "symfony/browser-kit:^7.4" "symfony/dom-crawler:^7.4" "symfony/css-selector:^7.4"
```

`nyholm/psr7` is only a convenient PSR-7/PSR-17 implementation. Any correct implementation can be used. The implementation is validated with the Symfony 7.4 components because they support the same PHP 8.3 minimum as Kaly Tests.

## Composition

A web client is an ordinary Test-scoped resource. The application owns its handler, bootstrapping and service replacement.

```php
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Web\WebClient;
use Nyholm\Psr7\Factory\Psr17Factory;

return ResourceDefinitions::create()
    ->factory(Psr17Factory::class, static fn (): Psr17Factory => new Psr17Factory())
    ->factory(
        WebClient::class,
        static fn (App $app, Psr17Factory $factory): WebClient => new WebClient(
            $app->requestHandler(),
            $factory,
            $factory,
        ),
    )
    ->tag(WebClient::class, 'web');
```

The default Test scope gives every case independent cookies, navigation state and documents. Several independent clients may be declared when a scenario needs several users or sessions.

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

## Architecture and ownership

Symfony BrowserKit already implements a large part of the browser-independent navigation model:

- cookie jar, expiration, domain, path and secure-cookie matching;
- history and redirect state;
- relative URL resolution;
- redirect method conversion or preservation;
- DOM form extraction and choice-control semantics through DomCrawler.

`WebClient` is therefore intentionally thin, but it is not merely a renamed BrowserKit facade. Kaly's layer provides the pieces BrowserKit does not own:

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
$form->submit(['email' => 'new@example.test']);
$form->submit(['title' => 'Draft'], 'deleteAction');
```

The optional submitter argument is an exact `name` or `id` of one enabled submit button or submit/image input associated with the form. Submitter-specific `formaction` and `formmethod` are honored.

Nested control names can be supplied either as leaf names or nested arrays:

```php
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
- single and multiple selects, including invalid-choice rejection;
- nested leaf names such as `form[email]`;
- controls associated through the HTML `form` attribute;
- submitters disabled directly or through a disabled `fieldset`;
- multiple submit buttons through an exact explicit submitter;
- submitter-specific `formaction` and `formmethod`.

POST form bodies preserve the ordered successful-control shape closely enough for supported controls, including empty-index multiple-select pairs such as `tags%5B%5D=a`; PHP-parsed parameters remain available through PSR-7. Names and values are form-url-encoded rather than rebuilt through `http_build_query()` from already parsed PHP arrays.

GET form submission follows browser behavior: successful controls **replace** the query string of the action. DomCrawler merges the original action query instead; Kaly corrects that operation because preserving unrelated parameters would make the test claim browser behavior that a browser does not perform.

### Explicitly unsupported form semantics

These operations throw `WebException` instead of being approximated:

- file inputs and file upload bodies;
- `multipart/form-data` and `text/plain` transport;
- methods other than GET and POST;
- repeated `name[]` controls other than a multiple select;
- duplicate non-radio controls with the same name;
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

BrowserKit implements the usual conversion to GET for 301/302/303 and preserves method plus request parameters for 307/308. Cookies are owned by BrowserKit's cookie jar and follow domain, path, secure and expiration semantics. Cross-origin navigation is refused by default even though every request remains in-process. Applications intentionally using several hosts can pass exact additional origins as the optional fifth `WebClient` constructor argument. Cookies still do not cross origins.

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
