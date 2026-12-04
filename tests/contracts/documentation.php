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
$releaseProcess = documentationFile($root . '/docs/release-process.md');
$composerJson = documentationFile($root . '/composer.json');
$ciWorkflow = documentationFile($root . '/.github/workflows/ci.yml');

function documentationText(string $contents): string
{
    return (string) preg_replace('/\\s+/', ' ', $contents);
}

$agentGuideText = documentationText($agentGuide);
$designText = documentationText($design);
$selectionText = documentationText($selection);
$readmeText = documentationText($readme);
$releaseProcessText = documentationText($releaseProcess);

foreach ([
    '## Economical validation workflow',
    '### Validation artifacts',
    'Temporary investigation',
    'Durable regression test',
    'Reusable validation record',
    'Full fresh validation',
    '## Project-level verification recipes',
    'verify:full',
    'Mago or PHPStan',
    '## Simultaneous agent execution',
    'RunContext',
    'WorkerContext',
    'worktrees',
    'external service',
    '--changed=REF',
    'failure-history',
] as $required) {
    documentationCheck(str_contains($agentGuideText, $required), 'Agent guide documents: ' . $required);
}

foreach ([
    '## Principles',
    '## Install and run a first test',
    '## Compose typed resources',
    '## Validate and observe',
    '## Explore without a permanent test',
    '## Portable validation evidence (experimental)',
    '## Progressive adoption',
    '## Documentation',
    '## Requirements',
    '## Contributing',
] as $required) {
    documentationCheck(str_contains($readme, $required), 'README keeps section: ' . $required);
}

documentationCheck(str_contains($readme, 'composer require --dev lekoala/kaly-tests'), 'README uses the published Packagist installation command.');
documentationCheck(str_contains($readme, 'img.shields.io/packagist/v/lekoala/kaly-tests'), 'README exposes a dynamic Packagist version badge.');
documentationCheck(str_contains($readme, 'actions/workflows/ci.yml/badge.svg'), 'README exposes a CI status badge.');
documentationCheck(str_contains($readme, 'img.shields.io/packagist/php-v/lekoala/kaly-tests'), 'README exposes a dynamic PHP requirement badge.');
documentationCheck(str_contains($gettingStarted, 'composer require --dev lekoala/kaly-tests'), 'Getting started uses the published Packagist installation command.');

documentationCheck(str_contains($gettingStarted, '## Project verification recipes'), 'Getting started has a project verification section.');
documentationCheck(str_contains($gettingStarted, '"verify:full"'), 'Getting started documents a full verification recipe.');
documentationCheck(str_contains($publicApi, 'dependsOnFiles(string ...$files): self'), 'Public API lists the file dependency signature.');
documentationCheck(str_contains($validationEvidence, '# Portable validation evidence (experimental)'), 'Validation evidence is explicitly experimental.');
documentationCheck(str_contains($validationEvidence, '## Current limitations'), 'Validation evidence keeps a current limitations section.');
documentationCheck(str_contains($designText, 'experimental'), 'Design marks portable evidence maturity.');
documentationCheck(str_contains($design, '## Non-goals'), 'Design keeps an explicit non-goals section.');
documentationCheck(str_contains($selection, '--changed=REF'), 'Selection documentation distinguishes referenced changed selection.');
documentationCheck(str_contains($readmeText, 'experimental'), 'README marks validation evidence maturity.');

documentationCheck(str_contains($composerJson, '"lekoala/kaly-di": "^0.6"'), 'Composer requires the supported Kaly DI 0.6 line.');
documentationCheck(!str_contains($composerJson, '^0.4'), 'Composer no longer declares Kaly DI 0.4 compatibility.');
documentationCheck(!str_contains($ciWorkflow, 'matrix.di'), 'CI no longer has a Kaly DI matrix axis.');
foreach (['8.3', '8.4', '8.5', '8.6', 'windows-latest', 'composer test:postgres', 'composer analyze'] as $required) {
    documentationCheck(str_contains($ciWorkflow, $required), 'CI preserves coverage: ' . $required);
}

foreach ([
    '## Repeatable release checklist',
    '### Before the release PR',
    '### After publication',
    '## Historical release records',
    'composer validate --strict',
    'composer require --dev lekoala/kaly-tests',
    'Kaly DI 0.6.0',
] as $required) {
    documentationCheck(str_contains($releaseProcessText, $required), 'Release process documents: ' . $required);
}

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
        'Crucible',
        'Packagist is not configured',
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
