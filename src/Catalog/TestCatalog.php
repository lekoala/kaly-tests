<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

/** @internal */
final class TestCatalog
{
    /**
     * @param array<string, string> $prefixes Prefix => family
     * @param array<string, CatalogEntry> $entries
     */
    public function __construct(
        public readonly string $path,
        public readonly string $sha256,
        public readonly array $prefixes,
        public readonly array $entries,
    ) {}

    public function entry(string $id): ?CatalogEntry
    {
        return $this->entries[$id] ?? null;
    }

    public function hasPrefix(string $prefix): bool
    {
        return isset($this->prefixes[$prefix]);
    }
}
