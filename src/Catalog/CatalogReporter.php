<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use function array_map;
use function implode;
use function sprintf;

/** @internal */
final class CatalogReporter
{
    /** @param list<CatalogDiagnostic> $inventoryDiagnostics */
    public function text(
        TestCatalog $catalog,
        CatalogIndex $index,
        bool $inventoryComplete,
        array $inventoryDiagnostics = [],
    ): string {
        $totals = $index->totals($catalog);
        $lines = [
            'Catalog: ' . $catalog->path,
            'SHA-256: ' . $catalog->sha256,
            '',
            sprintf('Documented scenarios:       %d', $totals['documented']),
            sprintf('Implemented scenarios:      %d', $totals['implemented']),
            sprintf('Missing implementations:    %d', $totals['missing']),
            sprintf('Unknown prefixes:           %d', $totals['unknownPrefixes']),
            sprintf('Unknown scenarios:          %d', $totals['unknownScenarios']),
            sprintf('Invalid references:         %d', $totals['invalidReferences']),
            sprintf('Duplicate implementations:  %d', $totals['duplicateImplementations']),
            sprintf('Uncataloged definitions:    %d', $totals['uncataloged']),
        ];

        if (!$inventoryComplete) {
            $lines[] = '';
            $lines[] = 'Inventory incomplete: completeness totals are not globally reliable.';
        }

        if ($index->missingScenarioIds($catalog) !== [] || $index->diagnostics !== [] || $inventoryDiagnostics !== []) {
            $lines[] = '';
        }

        foreach ($index->missingScenarioIds($catalog) as $id) {
            $entry = $catalog->entry($id);
            $lines[] = sprintf('MISSING %s — %s', $id, $entry->title ?? '');
        }

        foreach ($index->diagnostics as $diagnostic) {
            $lines[] = 'ERROR   ' . $diagnostic->format();
        }

        foreach ($inventoryDiagnostics as $diagnostic) {
            $lines[] = 'ERROR   ' . $diagnostic->format();
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param list<CatalogDiagnostic> $inventoryDiagnostics */
    public function document(
        TestCatalog $catalog,
        CatalogIndex $index,
        bool $inventoryComplete,
        array $inventoryDiagnostics = [],
    ): array {
        $scenarios = [];

        foreach ($catalog->entries as $id => $entry) {
            $implementations = $index->implementations[$id] ?? [];
            $scenarios[] = [
                'id' => $entry->id,
                'title' => $entry->title,
                'line' => $entry->line,
                'status' => $implementations === [] ? 'missing' : 'implemented',
                'implementations' => $implementations,
            ];
        }

        return [
            'schemaVersion' => 1,
            'kind' => 'catalog',
            'catalog' => [
                'path' => $catalog->path,
                'sha256' => $catalog->sha256,
            ],
            'inventoryComplete' => $inventoryComplete,
            'totals' => $index->totals($catalog),
            'scenarios' => $scenarios,
            'uncataloged' => $index->uncataloged,
            'diagnostics' => array_map(static fn(CatalogDiagnostic $diagnostic): array => $diagnostic->document(), [
                ...$index->diagnostics,
                ...$inventoryDiagnostics,
            ]),
        ];
    }
}
