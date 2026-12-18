<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Attribute;

/**
 * Marks a public method as a test, optionally with a scenario name.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Test
{
    public function __construct(
        public ?string $name = null,
    ) {}
}
