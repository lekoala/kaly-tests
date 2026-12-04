<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use InvalidArgumentException;

use function array_map;
use function implode;

/** @internal */
final class CatalogException extends InvalidArgumentException
{
    /** @param list<CatalogDiagnostic> $diagnostics */
    public function __construct(
        public readonly array $diagnostics,
    ) {
        parent::__construct(implode("\n", array_map(
            static fn(CatalogDiagnostic $diagnostic): string => $diagnostic->format(),
            $diagnostics,
        )));
    }
}
