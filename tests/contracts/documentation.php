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
$resources = documentationFile($root . '/docs/resources.md');
$temporalTests = documentationFile($root . '/docs/temporal-tests.md');
$selection = documentationFile($root . '/docs/selection.md');
$webTesting = documentationFile($root . '/docs/web-testing.md');
$releaseProcess = documentationFile($root . '/docs/release-process.md');
$upgrade = documentationFile($root . '/UPGRADE.md');
$composerJson = documentationFile($root . '/composer.json');
$contributing = documentationFile($root . '/CONTRIBUTING.md');
$packageJson = documentationFile($root . '/package.json');
$bunfig = documentationFile($root . '/bunfig.toml');
$gitattributes = documentationFile($root . '/.gitattributes');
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
$contributingText = documentationText($contributing);

foreach ([
    '## Economical validation workflow',
    '### Validation artifacts',
    'Temporary investigation',
    'Durable regression test',
    'Full fresh validation',
    '## Project-level verification recipes',
    'actual task interface',
    'full fresh validation recipe',
    'Mago or PHPStan',
    '## Simultaneous agent execution',
    'RunContext',
    'WorkerContext',
    'worktrees',
    'external service',
    '--changed=REF',
] as $required) {
    documentationCheck(str_contains($agentGuideText, $required), 'Agent guide documents: ' . $required);
}

foreach ([
    '## Principles',
    '## Install and run a first test',
    '## Compose typed resources',
    '## Validate and observe',
    '## Explore without a permanent test',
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
foreach (['php vendor/bin/mago analyze', 'php vendor/bin/kaly-tests --changed', 'php vendor/bin/kaly-tests --workers=4', 'no task runner is required'] as $required) {
    documentationCheck(str_contains($gettingStarted, $required), 'Getting started documents runner-agnostic verification: ' . $required);
}
documentationCheck(!str_contains($gettingStarted, 'PHP ?= php'), 'Getting started does not standardize project verification on Make.');
documentationCheck(str_contains($readme, 'php vendor/bin/kaly-tests'), 'README documents the portable explicit-PHP invocation.');
documentationCheck(str_contains($publicApi, 'php vendor/bin/kaly-tests'), 'Public API documents the portable explicit-PHP invocation.');
documentationCheck(str_contains($design, '## Non-goals'), 'Design keeps an explicit non-goals section.');
documentationCheck(str_contains($selection, '--changed=REF'), 'Selection documentation distinguishes referenced changed selection.');
documentationCheck(str_contains($selection, '## No validation memory'), 'Selection documents the no-validation-memory boundary.');
foreach (['| `run` or no command |', '| `plan` |', '| `mutate FILE:LINE` / `mutate FILE:START-END` |'] as $required) {
    documentationCheck(str_contains($publicApi, $required), 'Public API documents CLI command: ' . $required);
}
documentationCheck(str_contains($resources, 'Definitions::factory()'), 'Resources documentation contrasts kaly-di factory invocation.');
documentationCheck(str_contains($resources, 'must be registered too, except for'), 'Resources documentation excludes runtime contexts from the registration requirement.');
foreach (['## Installation', '## API', '## Composition', '## Example', 'psr/clock', 'Scope::Test', 'real time'] as $required) {
    documentationCheck(str_contains($temporalTests, $required), 'Temporal documentation keeps section or contract: ' . $required);
}
documentationCheck(str_contains($publicApi, '`TestClock` | `Kaly\\Tests\\Resource`'), 'Public API documents TestClock.');
documentationCheck(str_contains($resources, 'runtime-provided `RunContext` and `WorkerContext`'), 'Resources documentation names the runtime-provided context types.');
documentationCheck(str_contains($publicApi, 'does not receive the application container'), 'Public API documents resource factory invocation.');
documentationCheck(!str_contains($webTesting, 'bootForTests'), 'Web testing documentation does not use a hypothetical bootForTests method.');
documentationCheck(str_contains($publicApi, 'properties `response`, `currentUrl` and `document`'), 'Public API documents web state as properties.');
documentationCheck(str_contains($publicApi, 'property `value`'), 'Public API documents the expectation value property.');
documentationCheck(str_contains($publicApi, 'properties `reason`, `callerFile` and `callerLine`'), 'Public API documents assertion failure metadata properties.');
documentationCheck(!str_contains($publicApi, '`response(): ResponseInterface`'), 'Public API does not document the removed web response method.');
documentationCheck(str_contains($upgrade, '$web->response'), 'Upgrade guide documents web property migration.');
documentationCheck(str_contains($upgrade, 'expect($value)->toBeString()->value;'), 'Upgrade guide documents expectation property migration.');
documentationCheck(!str_contains($webTesting, 'requestHandler()'), 'Web testing documentation does not use a hypothetical requestHandler method.');
documentationCheck(str_contains($webTesting, 'use Kaly\\Core\\App;'), 'Web testing composition uses a real Kaly application example.');
documentationCheck(str_contains($webTesting, 'catch (Throwable $exception)'), 'Web testing composition shuts down the application after a boot failure.');
foreach ([$readme, $agentGuide, $gettingStarted, $publicApi, $selection] as $document) {
    foreach (['--catalog', '--require-complete', '--mutate=', '--plan'] as $removedCommand) {
        documentationCheck(!str_contains($document, $removedCommand), 'Removed command mode is undocumented: ' . $removedCommand);
    }
}
documentationCheck(str_contains(documentationFile($root . '/docs/mutation-proof.md'), 'php vendor/bin/kaly-tests mutate src/Price.php:42'), 'Mutation documentation uses the explicit-PHP mutate command.');
documentationCheck(!file_exists($root . '/docs/incremental-validation.md'), 'The removed incremental-validation document is absent.');
foreach ([
    '`kaly-tests --plan ...`',
    '`kaly-tests --catalog-check ...`',
    '`kaly-tests --mutate=src/Price.php:42 tests/Price.test.php`',
    '`--incremental` and incremental validation state',
    'automatic failure-history selection',
    '`--allow-risky`',
    '`complete` and `successful`',
    'full fresh `kaly-tests run`',
] as $required) {
    documentationCheck(str_contains($upgrade, $required), 'Upgrade guide documents migration: ' . $required);
}

foreach ([$readme, $agentGuide, $gettingStarted, $publicApi, $selection] as $document) {
    foreach (['--incremental', '--failed-history', '--no-failed-history', '--allow-risky', 'validation-reuse'] as $removed) {
        documentationCheck(!str_contains($document, $removed), 'Removed validation-memory option is undocumented: ' . $removed);
    }
}

documentationCheck(!str_contains($composerJson, 'lekoala/kaly-di'), 'Composer has no mandatory Kaly DI dependency.');
documentationCheck(!str_contains($composerJson, 'psr/container'), 'Composer has no mandatory psr/container dependency.');
documentationCheck(str_contains($composerJson, '"php": "^8.4"'), 'Composer requires PHP 8.4 as its only mandatory dependency.');
documentationCheck(!str_contains($composerJson, 'masterminds/html5'), 'Composer no longer constrains the transitive HTML5 parser directly.');
documentationCheck(!str_contains($webTesting, 'masterminds/html5:^2.8'), 'Web installation no longer requires a direct HTML5 parser constraint.');
documentationCheck(!str_contains($composerJson, '"scripts"'), 'Composer no longer owns repository task orchestration.');
$composerConfig = json_decode($composerJson, true);
documentationCheck(is_array($composerConfig), 'Composer configuration is valid JSON.');
documentationCheck(isset($composerConfig['suggest']['psr/clock']), 'Composer keeps psr/clock as an optional suggestion.');
documentationCheck(isset($composerConfig['require-dev']['psr/clock']), 'Composer installs psr/clock for repository validation.');
documentationCheck(!isset($composerConfig['require']['psr/clock']), 'Composer does not make psr/clock mandatory.');
$composerArchiveExclude = $composerConfig['archive']['exclude'] ?? null;
documentationCheck(is_array($composerArchiveExclude), 'Composer archive exclusions use the effective archive configuration.');
$gitattributeRules = [];

foreach (explode("\n", $gitattributes) as $gitattributeLine) {
    $gitattributeLine = trim($gitattributeLine);

    if ($gitattributeLine !== '' && !str_starts_with($gitattributeLine, '#')) {
        $gitattributeRules[] = $gitattributeLine;
    }
}

foreach (['/package.json', '/bunfig.toml', '/experiments'] as $archivePath) {
    documentationCheck(in_array($archivePath, $composerArchiveExclude, true), 'Composer archives exclude ' . $archivePath . ' through the effective archive configuration.');
    documentationCheck(in_array($archivePath . ' export-ignore', $gitattributeRules, true), 'Git archives exclude ' . $archivePath . ' through an active attribute.');
}

$package = json_decode($packageJson, true);
documentationCheck(is_array($package), 'The optional Bun package manifest is valid JSON.');
documentationCheck(($package['private'] ?? false) === true, 'The optional Bun package manifest is private.');
documentationCheck(!isset($package['dependencies']) && !isset($package['devDependencies']), 'The optional Bun interface has no JavaScript dependencies.');
$packageScripts = $package['scripts'] ?? null;
documentationCheck(is_array($packageScripts), 'The optional Bun package manifest exposes scripts.');
foreach ([
    'test-contracts' => 'php tests/run.php',
    'test-unit' => 'php bin/kaly-tests --tests=tests/unit',
    'test' => 'php tests/run.php && php bin/kaly-tests --tests=tests/unit',
    'test-no-assertions' => 'php -d zend.assertions=-1 tests/run.php && php -d zend.assertions=-1 bin/kaly-tests --tests=tests/unit',
    'lint' => 'php vendor/bin/mago lint',
    'analyze' => 'php vendor/bin/mago analyze src',
    'analyze-all' => 'php vendor/bin/mago analyze',
    'check' => 'php vendor/bin/mago lint && php vendor/bin/mago analyze src',
] as $script => $command) {
    documentationCheck(($packageScripts[$script] ?? null) === $command, 'The optional Bun script mirrors direct invocation: ' . $script);
}
documentationCheck(str_contains($bunfig, 'env = false'), 'The optional Bun configuration disables implicit dotenv loading.');
documentationCheck(str_contains($bunfig, 'shell = "bun"'), 'The optional Bun configuration selects the Bun shell.');
documentationCheck(str_contains($contributing, 'bun install` is not required'), 'Contributing documents that Bun installation of dependencies is unnecessary.');
documentationCheck(str_contains($contributing, '## Validation orchestration cost measurement'), 'Contributing records validation orchestration cost evidence.');
documentationCheck(str_contains($contributingText, 'Dependency installation and external PostgreSQL provisioning are excluded'), 'Validation cost evidence records its exclusions.');
documentationCheck(str_contains($gettingStarted, 'not mandatory target names'), 'Getting started keeps verification recipes semantic rather than runner-specific.');
documentationCheck(str_contains(documentationFile($root . '/tests/README.md'), 'not mandatory task-runner targets'), 'Tests README keeps validation recipes semantic rather than runner-specific.');
documentationCheck(!str_contains($ciWorkflow, 'kaly-di'), 'CI no longer exercises a Kaly DI compatibility matrix.');
foreach (['8.4', '8.5', '8.6', 'windows-latest', 'php tests/run.php', 'php bin/kaly-tests --tests=tests/unit', 'php -d zend.assertions=-1 tests/run.php', 'php tests/postgres.php', 'php vendor/bin/mago analyze src'] as $required) {
    documentationCheck(str_contains($ciWorkflow, $required), 'CI preserves coverage: ' . $required);
}
documentationCheck(!str_contains($ciWorkflow, "'8.3'"), 'CI no longer exercises unsupported PHP 8.3.');
documentationCheck(str_contains($ciWorkflow, 'PHP 8.4 / lowest dependencies'), 'CI runs lowest dependencies on the minimum supported PHP version.');

foreach ([
    '## Repeatable release checklist',
    '### Before the release PR',
    '### After publication',
    '## Historical release records',
    'composer validate --strict',
    'composer require --dev lekoala/kaly-tests',
] as $required) {
    documentationCheck(str_contains($releaseProcessText, $required), 'Release process documents: ' . $required);
}

foreach ([
    'README.md' => $readme,
    'docs/agent-guide.md' => $agentGuide,
    'docs/design.md' => $design,
    'docs/getting-started.md' => $gettingStarted,
    'docs/public-api.md' => $publicApi,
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
echo 'KALY_CONTRACT_COMPLETE name=documentation checks=' . DocumentationHarnessState::$checks . "\n";
