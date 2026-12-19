<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Definition\TestSource;

use function array_keys;
use function count;
use function preg_match;
use function sprintf;

/** @internal */
final class CatalogIndex
{
    /**
     * @param array<string, list<array{id: string, file: string, line: ?int, declarationKind: string, class: ?string, declaringClass: ?string, method: ?string, name: string}>> $implementations
     * @param array<string, array{id: string, title: string}> $metadataByDefinition
     * @param list<array{id: string, file: string, line: ?int, declarationKind: string, class: ?string, declaringClass: ?string, method: ?string, name: string}> $uncataloged
     * @param list<CatalogDiagnostic> $diagnostics
     */
    public function __construct(
        public readonly array $implementations,
        public readonly array $metadataByDefinition,
        public readonly array $uncataloged,
        public readonly array $diagnostics,
    ) {}

    /**
     * @param list<DiscoveredTest> $tests
     */
    public static function fromDiscovered(TestCatalog $catalog, array $tests, ?string $root): self
    {
        /** @var array<string, list<array{id: string, file: string, line: ?int, declarationKind: string, class: ?string, declaringClass: ?string, method: ?string, name: string}>> $implementations */
        $implementations = [];
        /** @var array<string, array{id: string, title: string}> $metadata */
        $metadata = [];
        $uncataloged = [];
        $diagnostics = [];

        foreach ($tests as $test) {
            $name = $test->definition->name();
            $source = TestSource::fromDefinition($test->definition, $root);
            $implementation = [
                'id' => $test->id,
                'file' => $source->declarationFile ?? $test->file,
                'line' => $source->declarationLine,
                ...$test->definition->declarationMetadata(),
            ];

            if (preg_match(CatalogParser::IDENTIFIER_PATTERN, $name) === 1) {
                $prefix = $name[0];

                if (!$catalog->hasPrefix($prefix)) {
                    $diagnostics[] = new CatalogDiagnostic(
                        'unknown-prefix',
                        sprintf('Definition "%s" uses unknown catalog prefix "%s".', $test->id, $prefix),
                        $implementation['file'],
                        $implementation['line'],
                    );
                    continue;
                }

                $entry = $catalog->entry($name);

                if ($entry === null) {
                    $diagnostics[] = new CatalogDiagnostic(
                        'unknown-scenario',
                        sprintf('Definition "%s" references unknown catalog scenario "%s".', $test->id, $name),
                        $implementation['file'],
                        $implementation['line'],
                    );
                    continue;
                }

                $implementations[$name][] = $implementation;
                $metadata[$test->id] = ['id' => $entry->id, 'title' => $entry->title];
                continue;
            }

            if (preg_match('/^[A-Z]\d/', $name) === 1) {
                $diagnostics[] = new CatalogDiagnostic(
                    'invalid-reference',
                    sprintf('Definition "%s" has malformed catalog reference "%s".', $test->id, $name),
                    $implementation['file'],
                    $implementation['line'],
                );
                continue;
            }

            $uncataloged[] = $implementation;
        }

        foreach ($implementations as $scenario => $definitions) {
            if (count($definitions) < 2) {
                continue;
            }

            foreach ($definitions as $implementation) {
                $diagnostics[] = new CatalogDiagnostic(
                    'duplicate-implementation',
                    sprintf('Scenario "%s" has a duplicate implementation at "%s".', $scenario, $implementation['id']),
                    $implementation['file'],
                    $implementation['line'],
                );
            }
        }

        return new self($implementations, $metadata, $uncataloged, $diagnostics);
    }

    /** @return array{id: string, title: string}|null */
    public function metadataForDefinition(string $definitionId): ?array
    {
        return $this->metadataByDefinition[$definitionId] ?? null;
    }

    /** @return list<string> */
    public function missingScenarioIds(TestCatalog $catalog): array
    {
        $missing = [];

        foreach (array_keys($catalog->entries) as $id) {
            if (!isset($this->implementations[$id])) {
                $missing[] = $id;
            }
        }

        return $missing;
    }

    /** @return array<string, int|null> */
    public function totals(TestCatalog $catalog, bool $inventoryComplete = true): array
    {
        $duplicateCount = 0;

        foreach ($this->implementations as $definitions) {
            if (count($definitions) > 1) {
                $duplicateCount += count($definitions);
            }
        }

        $unknownPrefixes = 0;
        $unknownScenarios = 0;
        $invalidReferences = 0;

        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->type === 'unknown-prefix') {
                $unknownPrefixes++;
            } elseif ($diagnostic->type === 'unknown-scenario') {
                $unknownScenarios++;
            } elseif ($diagnostic->type === 'invalid-reference') {
                $invalidReferences++;
            }
        }

        return [
            'documented' => count($catalog->entries),
            'implemented' => $inventoryComplete ? count($this->implementations) : null,
            'missing' => $inventoryComplete ? count($this->missingScenarioIds($catalog)) : null,
            'unknownPrefixes' => $unknownPrefixes,
            'unknownScenarios' => $unknownScenarios,
            'invalidReferences' => $invalidReferences,
            'duplicateImplementations' => $duplicateCount,
            'uncataloged' => $inventoryComplete ? count($this->uncataloged) : null,
        ];
    }
}
