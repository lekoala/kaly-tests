# PSR-7 response expectations

`expectResponse()` is an optional, framework-independent assertion surface for any PSR-7 `Psr\Http\Message\ResponseInterface` implementation. It does not require Kaly, PHPUnit or a particular HTTP client.

```php
use function Kaly\Tests\expectResponse;

expectResponse($response, 'created post response')
    ->toHaveStatus(201)
    ->toHaveHeader('content-type', 'application/json')
    ->toHaveLocation('/posts/1')
    ->toHaveJson(['id' => 1, 'ok' => true]);
```

Methods:

| Method | Meaning |
| --- | --- |
| `toHaveStatus(int $expected)` | Exact status code |
| `toHaveHeader(string $name, string $expected)` | Case-insensitive header name; exact PSR-7 header-line value |
| `notToHaveHeader(string $name)` | Header absence, case-insensitive |
| `toHaveLocation(string $expected)` | Exact `Location` header line; does not imply a redirect status |
| `toHaveBody(string $expected)` | Exact decoded body string |
| `toHaveBodyContaining(string $expected)` | Body substring |
| `toHaveJson(mixed $expected)` | Strict structural JSON comparison |
| `toHaveJsonSubset(mixed $expected)` | Recursive object subset, strict lists and strictly typed scalars |

Every method counts as exactly one assertion, including a malformed-JSON or unreadable-stream failure.

## JSON subsets

`toHaveJsonSubset()` is the partial counterpart of `toHaveJson()`. Objects are
recursive subsets: extra properties in the actual document are allowed. Lists
are strict: same length, same order, and each item is matched recursively.
Scalars and `null` use strict identity, including their type (`1`, `1.0` and
`"1"` differ). An empty JSON object `(object) []` and an empty JSON array `[]`
remain distinct.

```php
$client->get('/api/v1/contact/42')
    ->assertStatus(422);

expectResponse($response)
    ->toHaveJsonSubset([
        'status' => 422,
        'errors' => [['field' => 'email']],
    ]);
```

`toHaveJson()` is unchanged: it remains the complete, strict document
comparison. There is no JSONPath and no other assertion abstraction. Failure context, caller file/line and reporting are the same as for `expect()`.

## Installation

`psr/http-message` is a Composer suggestion, not a mandatory runtime dependency. Consumers that do not use `expectResponse()` can install and run kaly-tests without any PSR-7 package. To use the API, install the PSR interfaces and any implementation:

```sh
composer require --dev psr/http-message nyholm/psr7
```

`nyholm/psr7` is only the implementation used by this repository's integration fixtures; any correct PSR-7 implementation works.

## Headers

PSR-7 header names are case-insensitive. `toHaveHeader()` compares `getHeaderLine()` exactly, including comma joining of multiple values and whitespace as represented by the implementation. A missing header never matches an expected empty string. `toHaveLocation()` only checks the `Location` header line; assert a redirect status separately when needed.

## JSON

JSON comparison is strict:

- object/property order is irrelevant;
- array order matters;
- scalar types use strict identity (`1` differs from `1.0`, `true` differs from `1`);
- an empty JSON object differs from an empty array;
- scalar JSON values and `null` are supported;
- invalid JSON is an assertion failure, never a successful comparison with `null`;
- structures are limited to the decoder depth of 512 levels; recursive object references are rejected as non-JSON values instead of recursing indefinitely.

PHP arrays represent JSON arrays when they are lists and JSON objects when they are associative. Use `(object) []` for an expected empty JSON object. Numbers are decoded by PHP as `int` or `float`; very large integers, precision-sensitive decimals and numeric object keys are subject to PHP/jsonext representation limits. If exact decimal semantics matter, compare the canonical body string instead.

## Streams

Body assertions read the whole body only when the stream is seekable. The current position is restored afterwards. A non-seekable stream is an explicit assertion failure because consuming an unknown partial body would make the assertion unreliable. If a stream operation throws while reading or restoring the position, the expectation fails as an assertion failure with the original exception attached.

## Kaly TestClient integration

Kaly remains independent: kaly-tests does not depend on Kaly, and Kaly does not depend on kaly-tests. When a Kaly `TestResponse` exposes its PSR-7 response, pass it directly:

```php
$response = $client->get('/posts/1');

expectResponse($response->response(), 'post response')
    ->toHaveStatus(200)
    ->toHaveJson(['id' => 1, 'title' => 'Hello']);
```

Existing Kaly PHPUnit assertions are unaffected.
