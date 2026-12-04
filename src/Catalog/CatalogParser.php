<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use function array_keys;
use function array_map;
use function count;
use function file_get_contents;
use function hash;
use function implode;
use function is_file;
use function is_readable;
use function is_string;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/** @internal */
final class CatalogParser
{
    public const IDENTIFIER_PATTERN = '/\A[A-Z][0-9]{2}(?:\.[a-z][a-z0-9]*(?:-[a-z0-9]+)*)?\z/';

    public function parseFile(string $path, ?string $displayPath = null): TestCatalog
    {
        $displayPath ??= $path;
        if (!is_file($path) || !is_readable($path)) {
            throw new CatalogException([new CatalogDiagnostic(
                'missing-catalog',
                'Catalog file is missing or unreadable: ' . $displayPath,
                $displayPath,
            )]);
        }

        $contents = file_get_contents($path);

        if (!is_string($contents)) {
            throw new CatalogException([new CatalogDiagnostic(
                'unreadable-catalog',
                'Catalog file could not be read: ' . $displayPath,
                $displayPath,
            )]);
        }

        return $this->parse($contents, $displayPath, hash('sha256', $contents));
    }

    public function parse(string $contents, string $path, string $hash): TestCatalog
    {
        $lines = preg_split('/\r\n|\n|\r/', $contents);

        if ($lines === false) {
            $lines = [];
        }

        /** @var array<string, string> $prefixes */
        $prefixes = [];
        /** @var array<string, CatalogEntry> $entries */
        $entries = [];
        /** @var list<CatalogDiagnostic> $errors */
        $errors = [];
        $inFence = false;
        $fenceMarker = '';
        $fenceLength = 0;
        $inConventions = false;
        $sawConventions = false;
        $prefixTableState = 'none';
        $closingFence = [];
        $scenarioParts = [];
        /** @var array{id: string, title: string, line: int}|null $currentEntry */
        $currentEntry = null;
        /** @var list<string> $descriptionLines */
        $descriptionLines = [];

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $trimmed = trim($line);

            if (!$inFence && preg_match('/^(`{3,}|~{3,})/', $trimmed, $fenceMatch) === 1) {
                $inFence = true;
                $fenceMarker = $fenceMatch[1][0];
                $fenceLength = strlen($fenceMatch[1]);
                continue;
            }

            if ($inFence) {
                if (
                    preg_match('/^(`{3,}|~{3,})[ \t]*$/', $trimmed, $closingFence) === 1
                    && $closingFence[1][0] === $fenceMarker
                    && strlen($closingFence[1]) >= $fenceLength
                ) {
                    $inFence = false;
                    $fenceMarker = '';
                    $fenceLength = 0;
                }

                continue;
            }

            if (preg_match('/^#(\s|$)/', $line) === 1) {
                self::finishEntry($entries, $currentEntry, $descriptionLines);
                $inConventions = false;
                continue;
            }

            if (preg_match('/^##\s+(.+?)\s*$/', $line, $heading) === 1 && !str_starts_with(trim($line), '###')) {
                self::finishEntry($entries, $currentEntry, $descriptionLines);
                $inConventions = trim($heading[1]) === 'Identifier conventions';
                $sawConventions = $sawConventions || $inConventions;

                if ($inConventions) {
                    $prefixTableState = 'none';
                }

                continue;
            }

            if (preg_match('/^###\s+(.+?)\s*$/', $line, $scenarioHeading) === 1) {
                self::finishEntry($entries, $currentEntry, $descriptionLines);
                $headingText = $scenarioHeading[1];

                if ($headingText === '') {
                    continue;
                }

                if (preg_match('/^(.+?)\s+—\s+(.+)$/', $headingText, $scenarioParts) !== 1) {
                    if (preg_match('/^[A-Za-z]\d/', $headingText) === 1) {
                        $errors[] = new CatalogDiagnostic(
                            'malformed-scenario-heading',
                            sprintf('Malformed scenario heading "%s"; use "### ID — Title".', $headingText),
                            $path,
                            $lineNumber,
                        );
                    }

                    continue;
                }

                $id = trim($scenarioParts[1]);
                $title = trim($scenarioParts[2]);

                if (preg_match('/^[A-Za-z]\d/', $id) !== 1) {
                    continue;
                }

                if ($title === '') {
                    $errors[] = new CatalogDiagnostic(
                        'empty-scenario-title',
                        sprintf('Scenario "%s" requires a non-empty title.', $id),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if (preg_match(self::IDENTIFIER_PATTERN, $id) !== 1) {
                    $errors[] = new CatalogDiagnostic(
                        'invalid-scenario-identifier',
                        sprintf(
                            'Invalid scenario identifier "%s"; use an uppercase prefix, two digits and an optional lowercase dotted segment.',
                            $id,
                        ),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if (isset($entries[$id])) {
                    $errors[] = new CatalogDiagnostic(
                        'duplicate-scenario-identifier',
                        sprintf('Duplicate scenario identifier "%s".', $id),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                $currentEntry = ['id' => $id, 'title' => $title, 'line' => $lineNumber];
                continue;
            }

            if ($inConventions && str_starts_with($trimmed, '|')) {
                $cells = $this->tableCells($trimmed);

                if ($cells === null || count($cells) < 2) {
                    $errors[] = new CatalogDiagnostic(
                        'malformed-prefix-declaration',
                        'Malformed prefix declaration row in the identifier conventions table.',
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if ($prefixTableState === 'none') {
                    if ($cells[0] !== 'Prefix' || $cells[1] !== 'Family') {
                        $errors[] = new CatalogDiagnostic(
                            'malformed-prefix-table',
                            'The identifier conventions table must start with a "| Prefix | Family |" header row.',
                            $path,
                            $lineNumber,
                        );
                    }

                    $prefixTableState = 'header';
                    continue;
                }

                if ($prefixTableState === 'header') {
                    if (preg_match('/^:?-+:?$/', $cells[0]) !== 1 || preg_match('/^:?-+:?$/', $cells[1]) !== 1) {
                        $errors[] = new CatalogDiagnostic(
                            'malformed-prefix-table',
                            'The identifier conventions table requires a separator row after its header.',
                            $path,
                            $lineNumber,
                        );
                    }

                    $prefixTableState = 'separator';
                    continue;
                }

                $prefixTableState = 'rows';
                $prefix = $cells[0];
                $family = $cells[1];

                if ($prefix === 'Prefix' || preg_match('/^:?-+:?$/', $prefix) === 1) {
                    $errors[] = new CatalogDiagnostic(
                        'malformed-prefix-declaration',
                        'Additional header or separator rows are not valid prefix declarations.',
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if (preg_match('/^[A-Z]$/', $prefix) !== 1) {
                    $errors[] = new CatalogDiagnostic(
                        'malformed-prefix-declaration',
                        sprintf('Malformed scenario prefix "%s"; use one uppercase ASCII letter.', $prefix),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if ($family === '') {
                    $errors[] = new CatalogDiagnostic(
                        'empty-prefix-family',
                        sprintf('Scenario prefix "%s" requires a non-empty family name.', $prefix),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                if (isset($prefixes[$prefix])) {
                    $errors[] = new CatalogDiagnostic(
                        'duplicate-prefix-declaration',
                        sprintf('Duplicate scenario prefix "%s".', $prefix),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                $prefixes[$prefix] = $family;
                continue;
            }

            if ($currentEntry !== null) {
                $descriptionLines[] = $line;
            }
        }

        self::finishEntry($entries, $currentEntry, $descriptionLines);

        if (!$sawConventions) {
            $errors[] = new CatalogDiagnostic(
                'missing-identifier-conventions',
                'The catalog requires an "## Identifier conventions" section.',
                $path,
            );
        } elseif ($prefixTableState === 'header' || $prefixTableState === 'separator') {
            $errors[] = new CatalogDiagnostic(
                'malformed-prefix-table',
                'The identifier conventions table is incomplete.',
                $path,
            );
        } elseif ($prefixes === []) {
            $errors[] = new CatalogDiagnostic(
                'missing-prefix-declarations',
                'The identifier conventions section requires at least one prefix declaration.',
                $path,
            );
        }

        foreach (array_keys($entries) as $id) {
            $prefix = $id[0];

            if (!isset($prefixes[$prefix])) {
                $entry = $entries[$id];
                $errors[] = new CatalogDiagnostic(
                    'undeclared-scenario-prefix',
                    sprintf('Scenario "%s" uses undeclared prefix "%s".', $id, $prefix),
                    $path,
                    $entry->line,
                );
            }
        }

        if ($errors !== []) {
            throw new CatalogException($errors);
        }

        return new TestCatalog($path, $hash, $prefixes, $entries);
    }

    /** @return list<string>|null */
    private function tableCells(string $row): ?array
    {
        $row = trim($row);

        if (str_starts_with($row, '|')) {
            $row = substr($row, 1);
        }

        if (str_ends_with($row, '|')) {
            $row = substr($row, 0, -1);
        }

        $cells = preg_split('/\|/', $row);

        if ($cells === false) {
            return null;
        }

        return array_map('trim', $cells);
    }

    /**
     * @param array<string, CatalogEntry> $entries
     * @param array{id: string, title: string, line: int}|null $currentEntry
     * @param list<string> $descriptionLines
     */
    private static function finishEntry(array &$entries, ?array &$currentEntry, array &$descriptionLines): void
    {
        if ($currentEntry === null) {
            return;
        }

        $entries[$currentEntry['id']] = new CatalogEntry(
            $currentEntry['id'],
            $currentEntry['title'],
            trim(implode("\n", $descriptionLines)),
            $currentEntry['line'],
        );
        $currentEntry = null;
        $descriptionLines = [];
    }
}
