<?php

declare(strict_types=1);

/**
 * Independent documentation contract harness.
 *
 * Documentation is validated statically; the runner is not involved.
 */

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in documentation harness.' . "\n");
    exit(1);
}

echo 'Documentation contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class DocumentationHarnessState
{
    public static int $checks = 0;
}

function documentationCheck(bool $condition, string $message): void
{
    DocumentationHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function documentationFile(string $path): string
{
    $contents = file_get_contents($path);
    documentationCheck(is_string($contents), $path . ' is readable.');

    return (string) $contents;
}

$root = dirname(__DIR__, 2);
$readme = documentationFile($root . '/README.md');
$agentGuide = documentationFile($root . '/docs/agent-guide.md');
$design = documentationFile($root . '/docs/design.md');
$gettingStarted = documentationFile($root . '/docs/getting-started.md');
$publicApi = documentationFile($root . '/docs/public-api.md');
$validationEvidence = documentationFile($root . '/docs/validation-evidence.md');
$selection = documentationFile($root . '/docs/selection.md');

function documentationText(string $contents): string
{
    return (string) preg_replace('/\\s+/', ' ', $contents);
}

$agentGuideText = documentationText($agentGuide);
$gettingStartedText = documentationText($gettingStarted);
$designText = documentationText($design);
$selectionText = documentationText($selection);
$readmeText = documentationText($readme);

foreach ([
    'Temporary investigation',
    'Durable regression test',
    'Reusable validation record',
    'Full fresh validation',
    'verify:full',
    'Static analysis retains its normal project scope',
    'Do not add a global project lock by default',
    'Use unique temporary directories',
    'database schema',
    'mutable scenario state',
    'separate `--json`, `--junit`, `--events`',
    'Concurrent failure-history writers are serialized',
    'Do not treat test count or assertion count as a quality target',
] as $required) {
    documentationCheck(str_contains($agentGuideText, $required), 'Agent guide documents: ' . $required);
}

documentationCheck(str_contains($gettingStarted, '"verify"'), 'Getting started documents an application-owned verify recipe.');
documentationCheck(str_contains($gettingStarted, '"verify:full"'), 'Getting started documents a full verification recipe.');
documentationCheck(str_contains($gettingStartedText, 'full fresh validation recipe remains the integration and release safety net'), 'Getting started keeps fresh full validation as the safety net.');
documentationCheck(str_contains($publicApi, 'dependsOnFiles(string ...$files): self'), 'Public API lists the file dependency signature.');
documentationCheck(str_contains($validationEvidence, '# Portable validation evidence (experimental)'), 'Validation evidence is explicitly experimental.');
documentationCheck(str_contains($validationEvidence, '## Current limitations'), 'Validation evidence keeps a current limitations section.');
documentationCheck(str_contains($designText, 'implemented features, but portable evidence remains experimental'), 'Design distinguishes implemented features from experimental evidence.');
documentationCheck(str_contains($design, 'historical research'), 'Design distinguishes historical research.');
documentationCheck(str_contains($selectionText, 'full suite before integration'), 'Selection documentation keeps the full-run safety net.');
documentationCheck(str_contains($readmeText, 'portable evidence remains experimental'), 'README does not overstate validation evidence maturity.');

foreach ([
    'README.md' => $readme,
    'docs/agent-guide.md' => $agentGuide,
    'docs/design.md' => $design,
    'docs/getting-started.md' => $gettingStarted,
    'docs/public-api.md' => $publicApi,
    'docs/validation-evidence.md' => $validationEvidence,
] as $documentName => $contents) {
    foreach ([
        'not part of 0.2',
        'The 0.2 line',
        'For 0.1: parallel execution',
        'experimental spike',
        'not published on Packagist yet. Until the first release',
    ] as $stale) {
        documentationCheck(!str_contains($contents, $stale), 'Stale documentation statement absent (' . $stale . ') in ' . $documentName);
    }
}

$markdownFiles = array_merge(
    [$root . '/README.md'],
    glob($root . '/docs/*.md') ?: [],
);

foreach ($markdownFiles as $file) {
    $contents = documentationFile($file);

    if (preg_match_all('/\[[^\]]+\]\(([^)]+)\)/', $contents, $matches) !== false) {
        foreach ($matches[1] as $target) {
            $path = explode('#', $target, 2)[0];

            if ($path === '' || preg_match('/^[a-z]+:\/\//i', $path) === 1 || str_starts_with($path, 'mailto:')) {
                continue;
            }

            $resolved = realpath(dirname($file) . '/' . $path);
            documentationCheck($resolved !== false, basename($file) . ' link exists: ' . $target);
        }
    }
}

echo 'Documentation contract harness completed (' . DocumentationHarnessState::$checks . " checks).\n";
