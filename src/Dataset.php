<?php

declare(strict_types=1);

namespace Kaly\Tests;

use Attribute;

/**
 * Declares dataset rows for a class-based test method.
 *
 * Each row is one argument array. A string row key names the case; an integer
 * row key leaves it anonymous, mirroring TestDefinition::withDataset().
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Dataset
{
    /**
     * Rows are validated by discovery because PHP attributes cannot enforce
     * nested array shapes at runtime.
     *
     * @param array<int|string, mixed> $cases
     */
    public function __construct(
        public array $cases,
    ) {}
}
