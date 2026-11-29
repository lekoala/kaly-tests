<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Closure;
use Kaly\Tests\Assertion\Expectation;
use Kaly\Tests\Definition\TestDefinition;

function test(string $name, Closure $callback): TestDefinition
{
    return new TestDefinition($name, $callback);
}

function expect(mixed $actual): Expectation
{
    return new Expectation($actual);
}
