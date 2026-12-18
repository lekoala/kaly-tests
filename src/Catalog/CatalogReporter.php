<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use Kaly\Tests\Reporting\VisibleText;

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
        $totals = $index->totals($catalog, $inventoryComplete);
        $lines = [
            'Catalog: ' . VisibleText::of($catalog->path),
            'SHA-256: ' . $catalog->sha256,
            '',
            sprintf('Documented scenarios:       %d', $totals['documented']),
        ];

        if ($inventoryComplete) {
            $lines[] = sprintf('Implemented scenarios:      %d', $totals['implemented']);
            $lines[] = sprintf('Missing implementations:    %d', $totals['missing']);
        } else {
            $lines[] = 'Implemented scenarios:      unavailable';
            $lines[] = 'Missing implementations:    unavailable';
        }

        $lines[] = sprintf('Unknown prefixes:           %d', $totals['unknownPrefixes']);
        $lines[] = sprintf('Unknown scenarios:          %d', $totals['unknownScenarios']);
        $lines[] = sprintf('Invalid references:         %d', $totals['invalidReferences']);
        $lines[] = sprintf('Duplicate implementations:  %d', $totals['duplicateImplementations']);

        if ($inventoryComplete) {
            $lines[] = sprintf('Uncataloged definitions:    %d', $totals['uncataloged']);
        } else {
            $lines[] = 'Uncataloged definitions:    unavailable';
        }

        if (!$inventoryComplete) {
            $lines[] = '';
            $lines[] = 'Inventory invalid: implementation completeness is unavailable.';
        }

        $hasDetails = ($inventoryComplete && $index->missingScenarioIds($catalog) !== [])
            || $index->diagnostics !== []
            || $inventoryDiagnostics !== [];

        if ($hasDetails) {
            $lines[] = '';
        }

        if ($inventoryComplete) {
            foreach ($index->missingScenarioIds($catalog) as $id) {
                $entry = $catalog->entry($id);
                $lines[] = sprintf('MISSING %s — %s', VisibleText::of($id), VisibleText::of($entry->title ?? ''));
            }
        }

        foreach ($index->diagnostics as $diagnostic) {
            $lines[] = 'ERROR   ' . VisibleText::of($diagnostic->format());
        }

        foreach ($inventoryDiagnostics as $diagnostic) {
            $lines[] = 'ERROR   ' . VisibleText::of($diagnostic->format());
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
                'status' => $implementations === [] ? ($inventoryComplete ? 'missing' : 'unknown') : 'implemented',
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
            'inventoryStatus' => $inventoryComplete ? 'valid' : 'invalid',
            'totals' => $index->totals($catalog, $inventoryComplete),
            'scenarios' => $scenarios,
            'uncataloged' => $inventoryComplete ? $index->uncataloged : null,
            'diagnostics' => array_map(static fn(CatalogDiagnostic $diagnostic): array => $diagnostic->document(), [
                ...$index->diagnostics,
                ...$inventoryDiagnostics,
            ]),
        ];
    }
}
