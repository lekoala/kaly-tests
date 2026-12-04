<?php

declare(strict_types=1);

/**
 * Independent contract harness for Markdown test catalogs.
 *
 * Parser edge cases are checked directly; CLI behavior is checked through real
 * processes and disposable projects, never through the runner judging itself.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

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

foreach ([
    'duplicate scenario' => str_replace(
        '### Q05 — Missing scenario',
        "### Q05 — Missing scenario\n\n### Q05 — Duplicate",
        catalogDocument(),
    ),
    'undeclared prefix' => catalogDocument() . "\n\n### R01 — Undeclared prefix\n",
    'empty title' => catalogDocument() . "\n\n### Q06 —\n",
    'invalid identifier' => catalogDocument() . "\n\n### Q6 — Invalid\n",
    'missing conventions' => "### Q04 — No conventions\n",
] as $name => $invalidCatalog) {
    try {
        $parser->parse($invalidCatalog, 'invalid.md', 'hash');
        check(false, 'Parser rejects ' . $name . '.');
    } catch (CatalogException $exception) {
        check($exception->diagnostics !== [], 'Parser reports diagnostics for ' . $name . '.');
    }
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

$beforeCatalog = (string) file_get_contents($root . '/tests/catalog.md');
$result = runCatalogCli($root, ['--junit=tests/catalog.md']);
checkSame(2, $result['exit'], 'Output artifacts cannot overwrite the active catalog.');
checkSame(
    $beforeCatalog,
    (string) file_get_contents($root . '/tests/catalog.md'),
    'A rejected output artifact leaves the catalog unchanged.',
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
check(str_contains($result['stdout'], 'Catalog: docs/test-catalog.md'), 'Catalog reports use the explicit project-relative path.');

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
        \Kaly\Tests\test('U01.2grid', function (): void {}),
    ];
    PHP);
$result = runCatalogCli($invalidReferenceRoot, ['--catalog-check', '--json=invalid.json']);
checkSame(2, $result['exit'], 'Unknown and malformed references fail catalog inspection.');
$invalid = readJson($invalidReferenceRoot . '/invalid.json');
checkSame(1, $invalid['totals']['unknownScenarios'] ?? null, 'Unknown scenarios are reported distinctly.');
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

printf("Catalog contract harness passed (%d checks).\n", CatalogHarnessState::$checks);
exit(0);
