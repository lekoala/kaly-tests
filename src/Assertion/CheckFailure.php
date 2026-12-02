<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use RuntimeException;

/**
 * A failed external assertion, reported by `Kaly\Tests\check()`.
 *
 * A library that validates something outside the built-in assertion surface
 * (an OpenAPI contract, an XML schema, a snapshot) throws this to mean "the
 * check did not hold". Any other throwable is an execution error, not an
 * assertion failure. The distinction is deliberate: a broken validator and a
 * rejected value must not produce the same report.
 */
final class CheckFailure extends RuntimeException {}
