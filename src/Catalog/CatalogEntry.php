<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

/** @internal */
final class CatalogEntry
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $description,
        public readonly int $line,
    ) {}
}
