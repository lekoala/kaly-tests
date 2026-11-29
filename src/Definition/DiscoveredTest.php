<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

/** @internal */
final class DiscoveredTest
{
    public function __construct(
        public readonly string $id,
        public readonly string $file,
        public readonly TestDefinition $definition,
    ) {}
}
