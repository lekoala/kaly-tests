<?php

declare(strict_types=1);

/**
 * Independent contract harness for Markdown test catalogs.
 *
 * Parser edge cases are checked directly; CLI behavior is checked through real
 * processes and disposable projects, never through the runner judging itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Kaly\Tests\Catalog\CatalogDiagnostic;
use Kaly\Tests\Catalog\CatalogException;
use Kaly\Tests\Catalog\CatalogParser;

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in catalog harness.' . "\n");
    exit(1);
}

echo 'Catalog contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class CatalogHarnessState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $directories = [];
}

function check(bool $condition, string $message): void
{
    CatalogHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    CatalogHarnessState::$checks++;

    if ($expected !== $actual) {
        fwrite(
            STDERR,
            'FAIL: '
            . $message
            . "\n"
            . '  expected: '
            . var_export($expected, true)
            . "\n"
            . '  actual:   '
            . var_export($actual, true)
            . "\n",
        );
        exit(1);
    }
}

function makeTempDir(string $prefix): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . '-' . bin2hex(random_bytes(6));

    if (!mkdir($dir, 0o777, true) && !is_dir($dir)) {
        fwrite(STDERR, 'FAIL: Cannot create temp dir.' . "\n");
        exit(1);
    }

    CatalogHarnessState::$directories[] = $dir;

    return $dir;
}

function removeTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }

        $path = $item->getPathname();

        if ($item->isLink()) {
            unlink($path);
            continue;
        }

        if (!is_writable($path)) {
            chmod($path, 0o777);
        }

        $item->isDir() ? rmdir($path) : unlink($path);
    }

    if (!is_writable($dir)) {
        chmod($dir, 0o777);
    }

    rmdir($dir);
}

register_shutdown_function(static function (): void {
    foreach (CatalogHarnessState::$directories as $directory) {
        removeTree($directory);
    }
});

function putFile(string $root, string $relative, string $contents): void
{
    $path = $root . '/' . ltrim($relative, '/');
    $directory = dirname($path);

    if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
        fwrite(STDERR, 'FAIL: Cannot create fixture directory.' . "\n");
        exit(1);
    }

    file_put_contents($path, $contents);
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runProcess(array $args, string $cwd): array
{
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-catalog-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-catalog-err-');
    $pipes = [];
    $process = proc_open(
        $args,
        [0 => ['pipe', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']],
        $pipes,
        $cwd,
    );

    if (!is_resource($process)) {
        fwrite(STDERR, 'FAIL: Cannot launch process.' . "\n");
        exit(1);
    }

    fclose($pipes[0]);
    $exit = proc_close($process);
    $stdout = (string) file_get_contents($stdoutFile);
    $stderr = (string) file_get_contents($stderrFile);
    unlink($stdoutFile);
    unlink($stderrFile);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runCatalogCli(string $cwd, array $args = []): array
{
    return runProcess(array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests'], $args), $cwd);
}

function initGitProject(string $root): void
{
    foreach ([
        ['git', 'init'],
        ['git', 'config', 'user.email', 'catalog@example.test'],
        ['git', 'config', 'user.name',  'Catalog Harness'],
    ] as $command) {
        $result = runProcess($command, $root);
        checkSame(0, $result['exit'], 'Git fixture setup succeeds.');
    }
}

function commitGitProject(string $root): void
{
    $result = runProcess(['git', 'add', '.'], $root);
    checkSame(0, $result['exit'], 'Git fixture stages files.');
    $result = runProcess(['git', 'commit', '-m', 'fixture'], $root);
    checkSame(0, $result['exit'], 'Git fixture commits files.');
}

/** @return array<string, mixed> */
function readJson(string $path): array
{
    $document = json_decode((string) file_get_contents($path), true);
    check(is_array($document), 'JSON document can be decoded: ' . $path);

    return $document;
}

function catalogDocument(): string
{
    return <<<'MD'
        # Test catalog

        ## Identifier conventions

        | Prefix | Family | Responsibility |
        | --- | --- | --- |
        | Q | Queries | Query behavior |
        | U | User interface | Progressive enhancement |

        ```markdown
        ### Q99 — Example inside a fence
        ```

        ## Query behavior

        ### Q04 — HTML and JSON equivalence

        Both endpoints return the same rows.

        ### Q05 — Missing scenario

        ## Progressive enhancement

        ### U01.plain — Plain list without JavaScript
        MD;
}

function writeCatalogProject(string $root, string $definitions): void
{
    putFile($root, 'tests/catalog.md', catalogDocument());
    putFile($root, 'tests/one.test.php', $definitions);
}

$parser = new CatalogParser();
$catalog = $parser->parse(str_replace("\n", "\r\n", catalogDocument()), 'catalog.md', 'hash');
check(
    isset($catalog->entries['Q04'], $catalog->entries['Q05'], $catalog->entries['U01.plain']),
    'Parser reads simple and suffixed scenario identifiers from CRLF input.',
);
check(!isset($catalog->entries['Q99']), 'Parser ignores scenario-like headings inside fenced code examples.');
checkSame('HTML and JSON equivalence', $catalog->entries['Q04']->title, 'Parser reads canonical titles.');
checkSame('Q', $catalog->entries['Q04']->id[0], 'Parser preserves scenario identity.');
check(isset($catalog->prefixes['Q'], $catalog->prefixes['U']), 'Parser reads application-specific prefixes.');
$ordinaryCatalog = $parser->parse(
    catalogDocument() . "\n\n### Overview — Ordinary documentation\n",
    'ordinary.md',
    'hash',
);
checkSame(3, count($ordinaryCatalog->entries), 'Ordinary documentation headings do not become scenario entries.');

$appendixCatalog = $parser->parse(
    catalogDocument() . "\n# Appendix\n\n| Name | Value |\n| --- | --- |\n| notes | ignored |\n",
    'appendix.md',
    'hash',
);
check(isset($appendixCatalog->entries['Q04']), 'A top-level appendix heading ends the prefix-conventions section.');

$fencedCatalog = <<<'MD'
    # Test catalog

    ## Identifier conventions

    | Prefix | Family |
    | --- | --- |
    | Q | Queries |

    ````markdown
    ```
    ### Q98 — Inner fence
    ```
    ### Q99 — Still inside the outer fence
    ````

    ## Behavior

    ### Q04 — Real scenario
    MD;
$parsedFences = $parser->parse($fencedCatalog, 'fences.md', 'hash');
check(isset($parsedFences->entries['Q04']), 'A valid closing fence ends a fenced example.');
check(
    !isset($parsedFences->entries['Q98'], $parsedFences->entries['Q99']),
    'Shorter inner fences do not close a longer outer fence.',
);

$unclosedCatalog = <<<'MD'
    # Test catalog

    ## Identifier conventions

    | Prefix | Family |
    | --- | --- |
    | Q | Queries |

    ````markdown
    ### Q98 — Inside the example
    ``` php
    ### Q05 — Ignored before a valid close
    ````

    ## Behavior

    ### Q04 — Real scenario
    MD;
$parsedUnclosed = $parser->parse($unclosedCatalog, 'unclosed.md', 'hash');
check(isset($parsedUnclosed->entries['Q04']), 'A valid longer closing fence is still accepted.');
check(
    !isset($parsedUnclosed->entries['Q98'], $parsedUnclosed->entries['Q05']),
    'A fence marker with trailing example text is not a valid closing fence.',
);

foreach ([
    'empty family' => str_replace(
        '| Q | Queries |',
        '| Q |  |',
        "## Identifier conventions\n\n| Prefix | Family |\n| --- | --- |\n| Q | Queries |\n",
    ),
    'malformed table header' => "## Identifier conventions\n\n| Name | Family |\n| --- | --- |\n| Q | Queries |\n",
    'missing table separator' => "## Identifier conventions\n\n| Prefix | Family |\n| Q | Queries |\n",
    'empty prefix cell' => "## Identifier conventions\n\n| Prefix | Family |\n| --- | --- |\n|| Q | Queries |\n",
] as $name => $invalidTable) {
    try {
        $parser->parse($invalidTable, 'invalid-table.md', 'hash');
        check(false, 'Parser rejects an ' . $name . '.');
    } catch (CatalogException $exception) {
        check($exception->diagnostics !== [], 'Parser reports diagnostics for an ' . $name . '.');
    }
}

foreach ([
    'duplicate scenario' => str_replace(
        '### Q05 — Missing scenario',
        "### Q05 — Missing scenario\n\n### Q05 — Duplicate",
        catalogDocument(),
    ),
    'undeclared prefix' => catalogDocument() . "\n\n### R01 — Undeclared prefix\n",
    'empty title' => catalogDocument() . "\n\n### Q06 —\n",
    'invalid identifier' => catalogDocument() . "\n\n### Q6 — Invalid\n",
    'missing dash whitespace' => catalogDocument() . "\n\n### Q06—Invalid\n",
    'lowercase identifier' => catalogDocument() . "\n\n### q04 — Lowercase example\n",
    'missing conventions' => "### Q04 — No conventions\n",
] as $name => $invalidCatalog) {
    try {
        $parser->parse($invalidCatalog, 'invalid.md', 'hash');
        check(false, 'Parser rejects ' . $name . '.');
    } catch (CatalogException $exception) {
        check($exception->diagnostics !== [], 'Parser reports diagnostics for ' . $name . '.');
    }
}

try {
    $parser->parse(catalogDocument() . "\n\n### q04 — Lowercase example\n", 'invalid.md', 'hash');
    check(false, 'Parser rejects a lowercase scenario identifier.');
} catch (CatalogException $exception) {
    $messages = implode("\n", array_map(
        static fn (CatalogDiagnostic $diagnostic): string => $diagnostic->message,
        $exception->diagnostics,
    ));
    check(str_contains($messages, 'q04'), 'Lowercase identifier diagnostic names the malformed identifier.');
    check(str_contains($messages, 'uppercase prefix'), 'Lowercase identifier diagnostic explains the expected grammar.');
}

$root = makeTempDir('kaly-catalog-cli');
writeCatalogProject($root, <<<'PHP'
    <?php

    declare(strict_types=1);

    return [
        \Kaly\Tests\test('Q04', function (): void {
            \Kaly\Tests\expect(1)->toBe(1);
        })->with([], []),
        \Kaly\Tests\test('U01.plain', function (): void {
            \Kaly\Tests\expect(2)->toBe(2);
        })->skip('environment unavailable'),
        \Kaly\Tests\test('ordinary regression', function (): void {
            \Kaly\Tests\expect(3)->toBe(3);
        }),
    ];
    PHP);

$result = runCatalogCli($root, ['--catalog-check', '--json=catalog.json']);
checkSame(0, $result['exit'], 'Report-only catalog inspection succeeds with missing implementations.');
check(str_contains($result['stdout'], 'MISSING Q05 — Missing scenario'), 'Catalog report lists missing scenarios.');
check(
    str_contains($result['stdout'], 'Uncataloged definitions:    1'),
    'Catalog report counts uncataloged definitions.',
);
$document = readJson($root . '/catalog.json');
checkSame('catalog', $document['kind'] ?? null, 'Catalog JSON uses its own document kind.');
checkSame(true, $document['inventoryComplete'] ?? null, 'Catalog JSON marks the unrestricted inventory complete.');
checkSame(3, $document['totals']['documented'] ?? null, 'Catalog JSON counts documented scenarios.');
checkSame(
    2,
    $document['totals']['implemented'] ?? null,
    'Datasets and skipped definitions count as one existing implementation each.',
);
checkSame(1, $document['totals']['missing'] ?? null, 'Catalog JSON counts missing implementations.');
checkSame(1, $document['totals']['uncataloged'] ?? null, 'Catalog JSON counts uncataloged definitions.');

$result = runCatalogCli($root, ['--catalog-check', '--require-complete', '--json=strict-catalog.json']);
checkSame(1, $result['exit'], 'Strict completeness fails when scenarios are missing.');
check(is_file($root . '/strict-catalog.json'), 'Strict completeness still writes the structured report.');

$result = runCatalogCli($root, []);
checkSame(0, $result['exit'], 'Normal execution succeeds with a catalog.');
check(
    str_contains($result['stdout'], 'tests/one.test.php::Q04::#1 — HTML and JSON equivalence'),
    'Text execution output appends canonical titles to dataset cases without changing identities.',
);

$result = runCatalogCli($root, ['--json=run.json']);
checkSame(0, $result['exit'], 'Execution JSON succeeds with a catalog.');
$run = readJson($root . '/run.json');
checkSame('Q04', $run['tests'][0]['catalog']['id'] ?? null, 'Execution JSON exposes catalog metadata.');
checkSame('Q04', $run['tests'][1]['catalog']['id'] ?? null, 'Dataset cases inherit their parent definition title.');
check(
    array_key_exists('catalog', $run['tests'][3] ?? []) && ($run['tests'][3]['catalog'] ?? null) === null,
    'Execution JSON uses null for uncataloged results when a catalog is active.',
);

$result = runCatalogCli($root, ['--plan', '--json=plan.json']);
checkSame(0, $result['exit'], 'Plan succeeds with a catalog.');
check(
    str_contains($result['stdout'], 'catalog: Q04 — HTML and JSON equivalence'),
    'Text plans expose canonical catalog metadata.',
);
$plan = readJson($root . '/plan.json');
checkSame('Q04', $plan['tests'][0]['catalog']['id'] ?? null, 'Plan JSON exposes catalog metadata.');
check(
    array_key_exists('catalog', $plan['tests'][2] ?? []) && $plan['tests'][2]['catalog'] === null,
    'Plan JSON uses null for uncataloged definitions when a catalog is active.',
);

$result = runCatalogCli($root, ['--workers=2', '--json=parallel-run.json']);
checkSame(0, $result['exit'], 'Parallel execution succeeds with a catalog.');
$parallel = readJson($root . '/parallel-run.json');
checkSame(
    'Q04',
    $parallel['tests'][0]['catalog']['id'] ?? null,
    'Parallel execution preserves supervisor-resolved catalog metadata.',
);

$result = runCatalogCli($root, ['--catalog-check', '--changed']);
checkSame(2, $result['exit'], 'Catalog inspection rejects changed-file selection.');
$result = runCatalogCli($root, ['--catalog=tests/catalog.md', '--no-catalog']);
checkSame(2, $result['exit'], 'Conflicting catalog options are rejected.');
$result = runCatalogCli($root, ['--require-complete']);
checkSame(2, $result['exit'], 'Strict completeness requires catalog inspection.');

foreach ([
    '--allow-risky',
    '--failed-history=history.json',
    '--evidence-producer=local',
    '--trust-producer=ci',
    '--environment-fingerprint=contract',
    '--worker-timeout=600',
] as $incompatibleOption) {
    $result = runCatalogCli($root, ['--catalog-check', $incompatibleOption]);
    checkSame(2, $result['exit'], 'Catalog inspection rejects meaningless execution option ' . $incompatibleOption . '.');
    check(
        str_contains($result['stderr'], explode('=', $incompatibleOption, 2)[0]),
        'Catalog incompatibility diagnostics name ' . $incompatibleOption . '.',
    );
}

$beforeCatalog = (string) file_get_contents($root . '/tests/catalog.md');
$result = runCatalogCli($root, ['--junit=tests/catalog.md']);
checkSame(2, $result['exit'], 'Output artifacts cannot overwrite the active catalog.');
checkSame(
    $beforeCatalog,
    (string) file_get_contents($root . '/tests/catalog.md'),
    'A rejected output artifact leaves the catalog unchanged.',
);

foreach (['tests/catalog.md', 'tests/./catalog.md', 'tests/../tests/catalog.md'] as $historyAlias) {
    $result = runCatalogCli($root, ['--failed-history=' . $historyAlias]);
    checkSame(2, $result['exit'], 'The resolved failure-history path cannot overwrite the active catalog.');
    check(
        str_contains($result['stderr'], 'failure-history path'),
        'Failure-history catalog collisions are actionable.',
    );
}
checkSame(
    $beforeCatalog,
    (string) file_get_contents($root . '/tests/catalog.md'),
    'Rejected failure-history invocations leave the catalog unchanged.',
);

$result = runCatalogCli($root, ['--no-catalog', '--json=no-catalog.json']);
checkSame(0, $result['exit'], 'Catalog semantics can be disabled.');
$noCatalog = readJson($root . '/no-catalog.json');
check(
    !array_key_exists('catalog', $noCatalog['tests'][0] ?? []),
    'Catalog metadata is omitted when no catalog is active.',
);

$explicitRoot = makeTempDir('kaly-catalog-explicit');
putFile($explicitRoot, 'docs/test-catalog.md', catalogDocument());
putFile($explicitRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
$result = runCatalogCli($explicitRoot, ['--catalog=docs/test-catalog.md', '--catalog-check']);
checkSame(0, $result['exit'], 'An explicit catalog path overrides the conventional location.');
check(
    str_contains($result['stdout'], 'Catalog: docs/test-catalog.md'),
    'Catalog reports use the explicit project-relative path.',
);

$noCatalogRoot = makeTempDir('kaly-catalog-absent');
putFile($noCatalogRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('ordinary', function (): void {});
    PHP);
$result = runCatalogCli($noCatalogRoot, ['--catalog-check']);
checkSame(2, $result['exit'], 'Catalog inspection requires an available catalog.');
$result = runCatalogCli($noCatalogRoot, ['--catalog=missing.md']);
checkSame(2, $result['exit'], 'A missing explicit catalog is a configuration error.');

$emptyRoot = makeTempDir('kaly-catalog-empty');
putFile($emptyRoot, 'tests/catalog.md', catalogDocument());
$result = runCatalogCli($emptyRoot, ['--catalog-check']);
checkSame(0, $result['exit'], 'A valid empty inventory is reportable.');
check(
    str_contains($result['stdout'], 'MISSING Q04 — HTML and JSON equivalence'),
    'An empty inventory reports every scenario as missing.',
);

$invalidDiscoveryRoot = makeTempDir('kaly-catalog-invalid-discovery');
putFile($invalidDiscoveryRoot, 'tests/catalog.md', catalogDocument());
putFile($invalidDiscoveryRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    echo 'discovery side effect';

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
$result = runCatalogCli($invalidDiscoveryRoot, ['--catalog-check', '--json=invalid-discovery.json']);
checkSame(
    1,
    $result['exit'],
    'Catchable discovery failures make catalog inspection invalid rather than a configuration error.',
);
check(
    !str_contains($result['stdout'], 'MISSING Q04'),
    'Invalid discovery suppresses missing-implementation conclusions.',
);
check(
    str_contains($result['stdout'], 'Missing implementations:    unavailable'),
    'Invalid discovery suppresses authoritative completeness totals.',
);
$invalidDiscovery = readJson($invalidDiscoveryRoot . '/invalid-discovery.json');
checkSame(
    'invalid',
    $invalidDiscovery['inventoryStatus'] ?? null,
    'Invalid discovery writes an explicitly invalid structured report.',
);
checkSame(null, $invalidDiscovery['totals']['missing'], 'Invalid discovery writes no missing total.');
checkSame(
    'unknown',
    $invalidDiscovery['scenarios'][0]['status'] ?? null,
    'Invalid discovery marks unproven scenario status as unknown.',
);
checkSame(
    'invalid-inventory',
    $invalidDiscovery['diagnostics'][0]['type'] ?? null,
    'Invalid discovery includes actionable diagnostics.',
);

$invalidPlanningRoot = makeTempDir('kaly-catalog-invalid-planning');
putFile($invalidPlanningRoot, 'tests/catalog.md', catalogDocument());
putFile($invalidPlanningRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (MissingCatalogResource $resource): void {});
    PHP);
$result = runCatalogCli($invalidPlanningRoot, ['--catalog-check', '--json=invalid-planning.json']);
checkSame(1, $result['exit'], 'Planning failures make catalog inspection invalid.');
check(
    !str_contains($result['stdout'], 'MISSING Q05'),
    'Invalid planning suppresses missing-implementation conclusions.',
);
$invalidPlanning = readJson($invalidPlanningRoot . '/invalid-planning.json');
checkSame(false, $invalidPlanning['inventoryComplete'] ?? null, 'Invalid planning marks the inventory incomplete.');
checkSame(null, $invalidPlanning['totals']['implemented'], 'Invalid planning writes no implemented total.');
checkSame(
    'invalid-inventory',
    $invalidPlanning['diagnostics'][0]['type'] ?? null,
    'Invalid planning includes actionable diagnostics.',
);

$sideEffectRoot = makeTempDir('kaly-catalog-planning');
putFile($sideEffectRoot, 'tests/catalog.md', catalogDocument());
putFile($sideEffectRoot, 'tests/resources.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use Kaly\Tests\Resource\ResourceDefinitions;

    final class CatalogProbeResource
    {
    }

    return ResourceDefinitions::create()->factory(
        CatalogProbeResource::class,
        static function (): CatalogProbeResource {
            file_put_contents(__DIR__ . '/resource-acquired', 'yes');

            return new CatalogProbeResource();
        },
    );
    PHP);
putFile($sideEffectRoot, 'tests/probe.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (CatalogProbeResource $resource): void {
        file_put_contents(__DIR__ . '/callback-executed', 'yes');
    });
    PHP);
$result = runCatalogCli($sideEffectRoot, ['--catalog-check']);
checkSame(0, $result['exit'], 'Catalog inspection plans a resource-dependent definition.');
check(!is_file($sideEffectRoot . '/tests/resource-acquired'), 'Catalog inspection does not acquire resources.');
check(!is_file($sideEffectRoot . '/tests/callback-executed'), 'Catalog inspection does not execute callbacks.');
check(!is_dir($sideEffectRoot . '/.kaly-tests'), 'Catalog inspection does not read or write failure history.');

$invalidReferenceRoot = makeTempDir('kaly-catalog-invalid-reference');
writeCatalogProject($invalidReferenceRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return [
        \Kaly\Tests\test('Q99', function (): void {}),
        \Kaly\Tests\test('R01', function (): void {}),
        \Kaly\Tests\test('U01.2grid', function (): void {}),
    ];
    PHP);
$result = runCatalogCli($invalidReferenceRoot, ['--catalog-check', '--json=invalid.json']);
checkSame(2, $result['exit'], 'Unknown and malformed references fail catalog inspection.');
$invalid = readJson($invalidReferenceRoot . '/invalid.json');
checkSame(1, $invalid['totals']['unknownScenarios'] ?? null, 'Unknown scenarios are reported distinctly.');
checkSame(1, $invalid['totals']['unknownPrefixes'] ?? null, 'Unknown prefixes remain distinct from unknown scenarios.');
checkSame(1, $invalid['totals']['invalidReferences'] ?? null, 'Malformed references are reported distinctly.');

$duplicateRoot = makeTempDir('kaly-catalog-duplicates');
writeCatalogProject($duplicateRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return [
        \Kaly\Tests\test('Q04', function (): void {}),
    ];
    PHP);
putFile($duplicateRoot, 'tests/two.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
$result = runCatalogCli($duplicateRoot, ['--catalog-check']);
checkSame(2, $result['exit'], 'Duplicate scenario implementations fail catalog inspection.');
check(
    str_contains($result['stdout'], 'duplicate implementation'),
    'Duplicate implementations include actionable diagnostics.',
);

$lifecycleRoot = makeTempDir('kaly-catalog-lifecycle');
writeCatalogProject($lifecycleRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    });
    PHP);
$result = runCatalogCli($lifecycleRoot, ['--catalog-check', '--require-complete']);
checkSame(1, $result['exit'], 'Strict completeness initially reports the missing scenario.');
putFile($lifecycleRoot, 'tests/missing.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return [
        \Kaly\Tests\test('Q05', function (): void {
            \Kaly\Tests\expect(2)->toBe(2);
        }),
        \Kaly\Tests\test('U01.plain', function (): void {
            \Kaly\Tests\expect(3)->toBe(3);
        }),
    ];
    PHP);
$result = runCatalogCli($lifecycleRoot, ['--catalog-check', '--require-complete']);
checkSame(0, $result['exit'], 'Strict completeness succeeds after the missing definition is added.');
unlink($lifecycleRoot . '/tests/missing.test.php');
$result = runCatalogCli($lifecycleRoot, ['--catalog-check', '--require-complete']);
checkSame(1, $result['exit'], 'Removing the definition restores its missing status.');
$catalogWithoutQ05 = str_replace("### Q05 — Missing scenario\n", '', catalogDocument());
putFile($lifecycleRoot, 'tests/catalog.md', $catalogWithoutQ05);
putFile($lifecycleRoot, 'tests/missing.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q05', function (): void {});
    PHP);
$result = runCatalogCli($lifecycleRoot, ['--catalog-check']);
checkSame(2, $result['exit'], 'Removing a specification exposes its remaining PHP reference.');
check(
    str_contains($result['stdout'], 'unknown catalog scenario'),
    'Removed specifications produce unknown-scenario diagnostics.',
);

$titleRoot = makeTempDir('kaly-catalog-title');
writeCatalogProject($titleRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (int $value): void {
        \Kaly\Tests\expect($value)->toBe(2);
    })->with([1], [2]);
    PHP);
$exactId = 'tests/one.test.php::Q04::#1';
$result = runCatalogCli($titleRoot, ['--id=' . $exactId, '--failed-history=history.json']);
checkSame(1, $result['exit'], 'Exact dataset targeting executes the failing cataloged case.');
$history = readJson($titleRoot . '/history.json');
check(
    in_array($exactId, $history['failed'] ?? [], true),
    'Failure history records unchanged dataset execution identities.',
);
putFile(
    $titleRoot,
    'tests/catalog.md',
    str_replace('HTML and JSON equivalence', 'Replacement canonical title', catalogDocument()),
);
$result = runCatalogCli($titleRoot, ['--id=' . $exactId, '--failed-history=history.json']);
checkSame(1, $result['exit'], 'A catalog title change preserves exact dataset targeting.');
check(
    str_contains($result['stdout'], $exactId . ' — Replacement canonical title'),
    'A catalog title changes only report metadata, not execution identity.',
);
check(
    !str_contains((string) file_get_contents($titleRoot . '/history.json'), 'Replacement canonical title'),
    'Failure history does not depend on canonical catalog titles.',
);

$selectedRoot = makeTempDir('kaly-catalog-selected');
writeCatalogProject($selectedRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {
        \Kaly\Tests\expect(1)->toBe(1);
    });
    PHP);
putFile($selectedRoot, 'tests/unrelated.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q99', function (): void {});
    PHP);
initGitProject($selectedRoot);
commitGitProject($selectedRoot);
file_put_contents(
    $selectedRoot . '/tests/one.test.php',
    (string) file_get_contents($selectedRoot . '/tests/one.test.php') . "\n// changed\n",
);
$result = runCatalogCli($selectedRoot, ['--changed']);
checkSame(0, $result['exit'], 'Selected execution does not load unrelated definitions for catalog inspection.');
check(
    !str_contains($result['stderr'], 'unknown catalog scenario'),
    'Unselected invalid catalog references are not treated as global completeness errors.',
);

$partialDuplicateRoot = makeTempDir('kaly-catalog-partial-duplicates');
writeCatalogProject($partialDuplicateRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
putFile($partialDuplicateRoot, 'tests/two.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
initGitProject($partialDuplicateRoot);
commitGitProject($partialDuplicateRoot);
file_put_contents(
    $partialDuplicateRoot . '/tests/one.test.php',
    (string) file_get_contents($partialDuplicateRoot . '/tests/one.test.php') . "\n// changed one\n",
);
file_put_contents(
    $partialDuplicateRoot . '/tests/two.test.php',
    (string) file_get_contents($partialDuplicateRoot . '/tests/two.test.php') . "\n// changed two\n",
);
$result = runCatalogCli($partialDuplicateRoot, ['--changed']);
checkSame(2, $result['exit'], 'Observed duplicate implementations in partial discovery are rejected.');
check(!str_contains($result['stdout'], 'MISSING'), 'Partial duplicate rejection does not claim global completeness.');

$invalidChangedRoot = makeTempDir('kaly-catalog-invalid-changed');
putFile($invalidChangedRoot, 'tests/catalog.md', '### Q04 — Invalid without conventions' . "\n");
putFile($invalidChangedRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('ordinary', function (): void {});
    PHP);
initGitProject($invalidChangedRoot);
commitGitProject($invalidChangedRoot);
$result = runCatalogCli($invalidChangedRoot, ['--changed']);
checkSame(2, $result['exit'], 'An invalid active catalog fails even when changed-file selection is empty.');

$parallelRoot = makeTempDir('kaly-catalog-parallel-workers');
$parallelCatalog = "# Test catalog\n\n## Identifier conventions\n\n| Prefix | Family |\n| --- | --- |\n| Q | Queries |\n\n## Behavior\n";
$parallelDefinition = <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('@@ID@@', function (): void {
        usleep(50_000);
        \Kaly\Tests\expect(@@VALUE@@)->toBe(@@VALUE@@);
    });
    PHP;
for ($i = 1; $i <= 4; $i++) {
    $id = sprintf('Q%02d', $i);
    $parallelCatalog .= "\n### " . $id . ' — Parallel scenario ' . $i . "\n";
    putFile(
        $parallelRoot,
        'tests/q' . $i . '.test.php',
        str_replace(['@@ID@@', '@@VALUE@@'], [$id, (string) $i], $parallelDefinition),
    );
}
putFile($parallelRoot, 'tests/catalog.md', $parallelCatalog);
$result = runCatalogCli($parallelRoot, ['--workers=2', '--json=parallel-workers.json']);
checkSame(0, $result['exit'], 'Cataloged scenarios execute with multiple workers.');
$parallelWorkers = readJson($parallelRoot . '/parallel-workers.json');
$workerIds = [];
$catalogedResults = 0;
foreach ($parallelWorkers['tests'] ?? [] as $case) {
    if (isset($case['workerId'])) {
        $workerIds[$case['workerId']] = true;
    }

    if (($case['catalog']['id'] ?? null) !== null) {
        $catalogedResults++;
    }
}
checkSame(4, $catalogedResults, 'Every parallel cataloged result retains supervisor-resolved metadata.');
check(count($workerIds) > 1, 'Parallel metadata parity uses genuinely multiple executing workers.');

$malformedRoot = makeTempDir('kaly-catalog-malformed');
putFile(
    $malformedRoot,
    'tests/catalog.md',
    "## Identifier conventions\n\n| Prefix | Family |\n| --- | --- |\n| Q | Queries |\n\n### Q04 — First\n\n### Q04 — Duplicate\n",
);
putFile($malformedRoot, 'tests/one.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('ordinary', function (): void {});
    PHP);
$result = runCatalogCli($malformedRoot, []);
checkSame(2, $result['exit'], 'An invalid active catalog fails before execution.');
check(
    str_contains($result['stderr'], 'tests/catalog.md:9'),
    'Catalog parser diagnostics include source file and line.',
);

// --id accepts a catalog scenario identifier and resolves it, after discovery
// and without acquiring resources, to the one implementing definition.
$scenarioRoot = makeTempDir('kaly-catalog-scenario-id');
writeCatalogProject($scenarioRoot, <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (int $value): void {
        \Kaly\Tests\expect($value)->toBe($value);
    })->with([1], [2]);
    PHP);
putFile($scenarioRoot, 'tests/Nested/two.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('needs a resource', function (stdClass $probe): void {});
    PHP);
putFile($scenarioRoot, 'tests/resources.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\Resource\ResourceDefinitions::create()->factory(stdClass::class, static function (): stdClass {
        touch(dirname(__DIR__) . '/acquired');

        return new stdClass();
    });
    PHP);

$result = runCatalogCli($scenarioRoot, ['--id=Q04', '--plan', '--json=scenario-plan.json']);
checkSame(0, $result['exit'], 'A catalog scenario identifier can be planned through --id.');
$scenarioPlan = readJson($scenarioRoot . '/scenario-plan.json');
checkSame(
    ['tests/one.test.php::Q04'],
    array_column($scenarioPlan['tests'] ?? [], 'id'),
    'A scenario identifier resolves to the canonical execution identity.',
);
checkSame('targeted', $scenarioPlan['scope']['selection'] ?? null, 'A scenario target is reported as a targeted selection.');
check(str_contains($result['stdout'], 'tests/one.test.php::Q04::#2'), 'A scenario target plans every dataset case.');

$result = runCatalogCli($scenarioRoot, ['--id=Q04', '--json=scenario-run.json', '--failed-history=history.json']);
checkSame(0, $result['exit'], 'A catalog scenario identifier executes through --id.');
checkSame(
    ['tests/one.test.php::Q04::#1', 'tests/one.test.php::Q04::#2'],
    array_column(readJson($scenarioRoot . '/scenario-run.json')['tests'] ?? [], 'id'),
    'Executed cases keep their unchanged execution identities.',
);
check(!is_file($scenarioRoot . '/acquired'), 'Resolving a scenario target acquires no resource of other definitions.');

$result = runCatalogCli($scenarioRoot, ['--id=Q05', '--plan']);
checkSame(2, $result['exit'], 'A documented but unimplemented scenario is refused.');
check(
    str_contains($result['stderr'], 'Catalog scenario "Q05" is documented but has no implementation'),
    'An unimplemented scenario target has its own diagnostic.',
);

$result = runCatalogCli($scenarioRoot, ['--id=Q77', '--plan']);
checkSame(2, $result['exit'], 'An unknown scenario target is refused.');
check(str_contains($result['stderr'], 'Unknown catalog scenario "Q77"'), 'An unknown scenario target is named.');

$result = runCatalogCli($scenarioRoot, ['--no-catalog', '--id=Q04', '--plan']);
checkSame(2, $result['exit'], 'Without an active catalog, a bare identifier is not an execution identity.');
check(str_contains($result['stderr'], 'no catalog is active'), 'The refusal without a catalog explains how to target.');

$result = runCatalogCli($scenarioRoot, ['--id=tests/one.test.php::Q04::#2', '--plan', '--json=exact-plan.json']);
checkSame(0, $result['exit'], 'Exact identities keep working when a catalog is active.');

putFile($scenarioRoot, 'tests/Nested/three.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    return \Kaly\Tests\test('Q04', function (): void {});
    PHP);
$result = runCatalogCli($scenarioRoot, ['--id=Q04', '--plan']);
checkSame(2, $result['exit'], 'A scenario with several implementations is refused.');
check(
    str_contains($result['stderr'], 'duplicate implementation at "tests/Nested/three.test.php::Q04"'),
    'An ambiguous scenario target names its implementations.',
);

printf("Catalog contract harness passed (%d checks).\n", CatalogHarnessState::$checks);
exit(0);
