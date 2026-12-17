<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Attribute;

/**
 * Statically skips one class-based test method or every test of a class.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class Skip
{
    public function __construct(
        public string $reason,
    ) {}
}
