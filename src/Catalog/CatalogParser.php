<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use function array_keys;
use function array_map;
use function count;
use function explode;
use function file_get_contents;
use function hash_file;
use function implode;
use function is_file;
use function is_readable;
use function is_string;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_starts_with;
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
        $hash = hash_file('sha256', $path);

        if (!is_string($contents) || !is_string($hash)) {
            throw new CatalogException([new CatalogDiagnostic(
                'unreadable-catalog',
                'Catalog file could not be read: ' . $displayPath,
                $displayPath,
            )]);
        }

        return $this->parse($contents, $displayPath, $hash);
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
        $inConventions = false;
        $sawConventions = false;
        /** @var array{id: string, title: string, line: int}|null $currentEntry */
        $currentEntry = null;
        /** @var list<string> $descriptionLines */
        $descriptionLines = [];

        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            $trimmed = trim($line);

            if (preg_match('/^(```+|~~~+)/', $trimmed, $fenceMatch) === 1) {
                $marker = $fenceMatch[1];
                $kind = $marker[0];

                if (!$inFence) {
                    $inFence = true;
                    $fenceMarker = $kind;
                } elseif ($kind === $fenceMarker) {
                    $inFence = false;
                    $fenceMarker = '';
                }

                continue;
            }

            if ($inFence) {
                continue;
            }

            if (preg_match('/^##\s+(.+?)\s*$/', $line, $heading) === 1 && !str_starts_with(trim($line), '###')) {
                self::finishEntry($entries, $currentEntry, $descriptionLines);
                $inConventions = trim($heading[1]) === 'Identifier conventions';
                $sawConventions = $sawConventions || $inConventions;
                continue;
            }

            if (preg_match('/^###\s*(.*?)\s*$/', $line, $scenarioHeading) === 1) {
                self::finishEntry($entries, $currentEntry, $descriptionLines);
                $headingText = $scenarioHeading[1];

                if ($headingText === '') {
                    continue;
                }

                if (!str_contains($headingText, '—')) {
                    if (preg_match('/^[A-Z]\d/', $headingText) === 1) {
                        $errors[] = new CatalogDiagnostic(
                            'malformed-scenario-heading',
                            sprintf('Malformed scenario heading "%s"; use "### ID — Title".', $headingText),
                            $path,
                            $lineNumber,
                        );
                    }

                    continue;
                }

                [$id, $title] = array_map('trim', explode('—', $headingText, 2));

                if (preg_match('/^[A-Z]\d/', $id) !== 1) {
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
                        sprintf('Invalid scenario identifier "%s".', $id),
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
                $cells = preg_split('/\|/', trim($trimmed, '|'));

                if ($cells === false || count($cells) < 2) {
                    $errors[] = new CatalogDiagnostic(
                        'malformed-prefix-declaration',
                        'Malformed prefix declaration row in the identifier conventions table.',
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                $cells = array_map('trim', $cells);
                $prefix = $cells[0];

                if ($prefix === 'Prefix' || preg_match('/^:?-+:?$/', $prefix) === 1) {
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

                if (isset($prefixes[$prefix])) {
                    $errors[] = new CatalogDiagnostic(
                        'duplicate-prefix-declaration',
                        sprintf('Duplicate scenario prefix "%s".', $prefix),
                        $path,
                        $lineNumber,
                    );
                    continue;
                }

                $prefixes[$prefix] = $cells[1] ?? '';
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
        } elseif ($prefixes === []) {
            $errors[] = new CatalogDiagnostic(
                'missing-prefix-declarations',
                'The identifier conventions section requires at least one prefix declaration.',
                $path,
            );
        }

        foreach (array_keys($entries) as $id) {
            $prefix = $id[0];

            if (!$this->hasDeclaredPrefix($prefixes, $prefix)) {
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

    /** @param array<string, string> $prefixes */
    private function hasDeclaredPrefix(array $prefixes, string $prefix): bool
    {
        return isset($prefixes[$prefix]);
    }
}
