<?php

declare(strict_types=1);

/**
 * Independent contract harness for portable validation evidence.
 *
 * Uses CLI black-box scenarios and explicit checks; the runner is never used
 * to judge its own verification behavior.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$expectedAssertions = getenv('KALY_TEST_EXPECT_ASSERTIONS');

if ($expectedAssertions !== false && (string) ini_get('zend.assertions') !== $expectedAssertions) {
    fwrite(STDERR, 'FAIL: zend.assertions mismatch in validation harness.' . "\n");
    exit(1);
}

echo 'Validation contract harness running with zend.assertions=' . ini_get('zend.assertions') . ".\n";

final class ValidationHarnessState
{
    public static int $checks = 0;

    /** @var list<string> */
    public static array $directories = [];
}

function check(bool $condition, string $message): void
{
    ValidationHarnessState::$checks++;

    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
}

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    ValidationHarnessState::$checks++;

    if ($expected !== $actual) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n"
            . '  expected: ' . var_export($expected, true) . "\n"
            . '  actual:   ' . var_export($actual, true) . "\n");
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

    ValidationHarnessState::$directories[] = $dir;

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
    foreach (ValidationHarnessState::$directories as $directory) {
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
    $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-validation-out-');
    $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-validation-err-');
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
function runGit(string $root, array $args, bool $required = true): array
{
    $result = runProcess(array_merge(['git', '-C', $root, '-c', 'user.name=Probe', '-c', 'user.email=probe@example.com'], $args), $root);

    if ($required && $result['exit'] !== 0) {
        fwrite(STDERR, 'FAIL: git ' . implode(' ', $args) . "\n" . $result['stderr']);
        exit(1);
    }

    return $result;
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string} */
function runCli(string $cwd, array $args, array $phpArgs = []): array
{
    $bin = dirname(__DIR__, 2) . '/bin/kaly-tests';

    return runProcess(array_merge([PHP_BINARY], $phpArgs, [$bin], $args), $cwd);
}

/** @param list<string> $args @return array{exit: int, stdout: string, stderr: string, json: array<array-key, mixed>} */
function runJson(string $cwd, array $args, array $phpArgs = []): array
{
    $report = $cwd . '/run-report.json';

    if (is_file($report)) {
        unlink($report);
    }

    $result = runCli($cwd, array_merge($args, ['--json=run-report.json']), $phpArgs);
    $decoded = json_decode((string) file_get_contents($report), true);
    check(is_array($decoded), 'JSON report must decode for: ' . implode(' ', $args) . "\n" . $result['stdout'] . $result['stderr']);
    $result['json'] = $decoded;

    return $result;
}

function subjectCode(int $value = 42, string $marker = ''): string
{
    return <<<PHP
<?php
declare(strict_types=1);
namespace CacheFixture;

// {$marker}
final class Subject
{
    public static function value(): int
    {
        return {$value};
    }
}
PHP;
}

function makeGitProject(?string $testCode = null): string
{
    $root = makeTempDir('kaly-validation-contract-');
    putFile($root, 'bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);
PHP);
    putFile($root, 'src/Subject.php', subjectCode());
    putFile($root, 'tests/evidence.test.php', "<?php\ndeclare(strict_types=1);\n\n" . ($testCode ?? <<<'PHP'
return [
    \Kaly\Tests\test('pure value', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP) . "\n");
    runGit($root, ['init', '-q']);
    runGit($root, ['add', 'bootstrap.php', 'src/Subject.php', 'tests/evidence.test.php']);
    runGit($root, ['-c', 'user.name=Probe', '-c', 'user.email=probe@example.com', 'commit', '-qm', 'initial']);

    return $root;
}

/** @param list<string> $files */
function commitFiles(string $root, array $files, string $message): string
{
    runGit($root, array_merge(['add'], $files));
    runGit($root, ['-c', 'user.name=Probe', '-c', 'user.email=probe@example.com', 'commit', '-qm', $message]);

    return trim(runGit($root, ['rev-parse', 'HEAD'])['stdout']);
}

function head(string $root): string
{
    return trim(runGit($root, ['rev-parse', 'HEAD'])['stdout']);
}

function publishEvidence(string $root, string $file = 'evidence.json'): void
{
    runGit($root, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', $file, 'HEAD']);
}

function cloneProject(string $root): string
{
    $clone = makeTempDir('kaly-validation-clone-');
    rmdir($clone);
    runProcess(['git', '-c', 'core.autocrlf=false', 'clone', '-q', $root, $clone], $root);
    runGit($clone, ['fetch', 'origin', 'refs/notes/kaly-tests:refs/notes/kaly-tests']);

    return $clone;
}

/** @return array<array-key, mixed> */
function readJsonFile(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true);
    check(is_array($decoded), 'JSON file must decode: ' . $path);

    return $decoded;
}

// Produce evidence, publish it explicitly through Git Notes, and reuse it.
$root = makeGitProject();
$write = runJson($root, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json', '--evidence-producer=ci-a']);
checkSame(0, $write['exit'], 'Evidence production run passes.');
checkSame(1, $write['json']['verification']['written'] ?? null, 'One fresh success is written as evidence.');
$manifest = readJsonFile($root . '/evidence.json');
$initialCommit = head($root);
checkSame(2, $manifest['schemaVersion'] ?? null, 'Evidence manifest uses schema version 2.');
checkSame($initialCommit, $manifest['commit'] ?? null, 'The manifest is contextualized by HEAD.');
checkSame('ci-a', $manifest['producer'] ?? null, 'The producer is explicit.');
checkSame(1, count($manifest['cases'] ?? []), 'One case is attested.');
publishEvidence($root);

$notesBefore = trim(runGit($root, ['rev-parse', 'refs/notes/kaly-tests'])['stdout']);
$reuse = runJson($root, ['--bootstrap=bootstrap.php', '--reuse-from=HEAD']);
$notesAfter = trim(runGit($root, ['rev-parse', 'refs/notes/kaly-tests'])['stdout']);
checkSame(0, $reuse['exit'], 'Evidence reuse run passes.');
check(str_contains($reuse['stdout'], 'REUSED'), 'Reused evidence is explicit in text output.');
checkSame(1, $reuse['json']['verification']['reused'] ?? null, 'One proof is reused.');
checkSame(0, $reuse['json']['tests'][0]['assertions'] ?? null, 'A reused proof has no fresh assertions.');
checkSame(1, $reuse['json']['tests'][0]['evidenceAssertions'] ?? null, 'Original assertion count remains separate.');
checkSame('validation-reuse', $reuse['json']['tests'][0]['evidenceStatus'] ?? null, 'Evidence status is explicit.');
checkSame($initialCommit, $reuse['json']['tests'][0]['evidenceCommit'] ?? null, 'Original execution commit is preserved.');
checkSame('ci-a', $reuse['json']['tests'][0]['evidenceProducer'] ?? null, 'Original producer is reported.');
checkSame($notesBefore, $notesAfter, 'Reusing evidence does not write Git notes.');
checkSame([], glob($root . '/.kaly-tests/success-cache/*') ?: [], 'No local success-cache volume is used.');

// Catalog titles are reporting metadata, not implicit evidence inputs. Reused
// results therefore use the catalog title current at reporting time.
$catalogEvidenceRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('Q04', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($catalogEvidenceRoot, 'tests/catalog.md', <<<'MD'
# Test catalog

## Identifier conventions

| Prefix | Family |
| --- | --- |
| Q | Queries |

## Behavior

### Q04 — Original canonical title
MD);
commitFiles($catalogEvidenceRoot, ['tests/catalog.md', 'tests/evidence.test.php'], 'catalog evidence');
$catalogEvidenceWrite = runJson($catalogEvidenceRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json', '--evidence-producer=ci-a']);
checkSame(0, $catalogEvidenceWrite['exit'], 'Cataloged evidence production passes.');
publishEvidence($catalogEvidenceRoot);
putFile(
    $catalogEvidenceRoot,
    'tests/catalog.md',
    str_replace('Original canonical title', 'Current canonical title', (string) file_get_contents($catalogEvidenceRoot . '/tests/catalog.md')),
);
$catalogEvidenceReuse = runJson($catalogEvidenceRoot, ['--bootstrap=bootstrap.php', '--reuse-from=HEAD']);
checkSame(0, $catalogEvidenceReuse['exit'], 'Cataloged evidence reuse passes after a title-only catalog edit.');
checkSame(1, $catalogEvidenceReuse['json']['verification']['reused'] ?? null, 'A catalog title alone does not invalidate portable evidence.');
check(
    str_contains($catalogEvidenceReuse['stdout'], 'tests/evidence.test.php::Q04 — Current canonical title'),
    'Reused validation results receive the current canonical catalog title.',
);
checkSame('Q04', $catalogEvidenceReuse['json']['tests'][0]['catalog']['id'] ?? null, 'Reused validation results retain catalog metadata in JSON.');

// An explicit catalog file dependency is part of portable evidence and of
// conservative changed-file selection when the application declares both.
$catalogDependencyRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('Q04', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('tests/catalog.md'),
];
PHP);
putFile($catalogDependencyRoot, 'tests/catalog.md', <<<'MD'
# Test catalog

## Identifier conventions

| Prefix | Family |
| --- | --- |
| Q | Queries |

## Behavior

### Q04 — Declared specification dependency
MD);
putFile($catalogDependencyRoot, 'tests/selection.php', <<<'PHP'
<?php

declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests')
    ->invalidateOn('tests/catalog.md');
PHP);
commitFiles($catalogDependencyRoot, ['tests/catalog.md', 'tests/evidence.test.php', 'tests/selection.php'], 'catalog dependency');
$catalogDependencyWrite = runJson($catalogDependencyRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json']);
checkSame(0, $catalogDependencyWrite['exit'], 'Explicit catalog dependency evidence production passes.');
publishEvidence($catalogDependencyRoot);
$catalogDependencyClone = cloneProject($catalogDependencyRoot);
$catalogDependencyReuse = runJson($catalogDependencyClone, ['--bootstrap=bootstrap.php', '--reuse-from=' . head($catalogDependencyRoot)]);
checkSame(1, $catalogDependencyReuse['json']['verification']['reused'] ?? null, 'Explicit catalog dependencies remain portable across checkouts.');
putFile(
    $catalogDependencyClone,
    'tests/catalog.md',
    str_replace('Declared specification dependency', 'Changed specification dependency', (string) file_get_contents($catalogDependencyClone . '/tests/catalog.md')),
);
$catalogDependencyChange = runJson($catalogDependencyClone, ['--bootstrap=bootstrap.php', '--changed', '--no-failed-history', '--reuse-from=' . head($catalogDependencyRoot)]);
checkSame(0, $catalogDependencyChange['exit'], 'Changed catalog dependency execution still passes.');
checkSame(1, $catalogDependencyChange['json']['verification']['missingEvidence'] ?? null, 'Changing an explicitly dependent catalog invalidates its portable evidence.');
checkSame('executed', $catalogDependencyChange['json']['tests'][0]['evidenceStatus'] ?? null, 'Changed-file selection executes the catalog-dependent validation.');
check(
    str_contains($catalogDependencyChange['stderr'], 'tests/catalog.md'),
    'Changed-file selection reports the explicit catalog invalidation input.',
);

// The same proof is reusable in an independent checkout after explicit notes fetch.
$clone = cloneProject($root);
$crossCheckout = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=HEAD']);
checkSame(1, $crossCheckout['json']['verification']['reused'] ?? null, 'Evidence is reusable in an independent checkout.');

// A later commit does not invalidate evidence when effective inputs are unchanged.
putFile($clone, 'README.md', "unrelated\n");
$newCommit = commitFiles($clone, ['README.md'], 'unrelated');
$acrossCommit = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $acrossCommit['json']['verification']['reused'] ?? null, 'Evidence survives an unrelated commit because the commit is not part of the fingerprint.');
checkSame($initialCommit, $acrossCommit['json']['tests'][0]['evidenceCommit'] ?? null, 'Cross-commit reuse retains original provenance.');
check($newCommit !== $initialCommit, 'The unrelated commit really differs.');

// Missing, corrupt and untrusted evidence all mean real execution.
$missing = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=HEAD']);
checkSame(1, $missing['json']['verification']['missingEvidence'] ?? null, 'A missing note executes as missing evidence.');
check(str_contains($missing['stderr'], 'no validation note found'), 'A missing note is diagnosed.');
$untrusted = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit, '--trust-producer=other-ci']);
checkSame(1, $untrusted['json']['verification']['missingEvidence'] ?? null, 'Evidence from an unapproved producer is not reused.');
check(str_contains($untrusted['stderr'], 'not trusted'), 'Producer rejection is explicit.');
putFile($clone, 'good-note.json', (string) file_get_contents($root . '/evidence.json'));
putFile($clone, 'bad-note.json', '{bad json');
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'bad-note.json', 'HEAD~1']);
$corrupt = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $corrupt['json']['verification']['missingEvidence'] ?? null, 'A corrupt manifest executes as missing evidence.');
check(str_contains($corrupt['stderr'], 'corrupt or incompatible'), 'Corrupt evidence is diagnosed.');
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'good-note.json', $initialCommit], false);

// Changed dependencies and execution conditions invalidate the proof.
putFile($clone, 'src/Subject.php', subjectCode(42, 'changed input'));
$changedDependency = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $changedDependency['json']['verification']['missingEvidence'] ?? null, 'A changed declared dependency executes.');
check(str_contains($changedDependency['stdout'], 'PASSED'), 'A changed dependency really executes.');
putFile($clone, 'src/Subject.php', subjectCode());
$changedEnvironment = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit], ['-d', 'serialize_precision=1']);
checkSame(1, $changedEnvironment['json']['verification']['missingEvidence'] ?? null, 'An incompatible PHP environment executes.');

// An explicit reproducible environment identity participates in the environment fingerprint.
$explicitWrite = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--write-evidence=explicit.json',
    '--evidence-producer=ci-a',
    '--environment-fingerprint=container-image@sha256:contract',
]);
checkSame(0, $explicitWrite['exit'], 'Evidence can be produced with an explicit environment identity.');
$explicitCommit = head($clone);
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'explicit.json', $explicitCommit]);
$explicitReuse = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--reuse-from=' . $explicitCommit,
    '--environment-fingerprint=container-image@sha256:contract',
]);
checkSame(1, $explicitReuse['json']['verification']['reused'] ?? null, 'The same explicit environment identity reuses evidence.');
$explicitMismatch = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--reuse-from=' . $explicitCommit,
    '--environment-fingerprint=container-image@sha256:other',
]);
checkSame(1, $explicitMismatch['json']['verification']['missingEvidence'] ?? null, 'A different explicit environment identity executes.');
// Parallel evidence is produced only after all worker environments are verified homogeneous.
putFile($clone, 'tests/parallel-second.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('second pure value', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
$parallelWrite = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--write-evidence=parallel.json',
    '--evidence-producer=ci-parallel',
    '--environment-fingerprint=parallel-contract',
]);
checkSame(0, $parallelWrite['exit'], 'Parallel evidence production passes when worker environments match.');
checkSame(2, $parallelWrite['json']['verification']['written'] ?? null, 'Homogeneous parallel executions write evidence.');
$parallelManifest = readJsonFile($clone . '/parallel.json');
checkSame('ci-parallel', $parallelManifest['producer'] ?? null, 'Parallel evidence records the current publisher.');
$parallelRepeat = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--write-evidence=parallel-repeat.json',
    '--evidence-producer=ci-parallel',
    '--environment-fingerprint=parallel-contract',
]);
checkSame(0, $parallelRepeat['exit'], 'Repeated parallel evidence production passes.');
checkSame(
    (string) file_get_contents($clone . '/parallel.json'),
    (string) file_get_contents($clone . '/parallel-repeat.json'),
    'Parallel evidence documents are deterministic.',
);
$parallelCommit = head($clone);
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'parallel.json', $parallelCommit]);
$parallelReuse = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(0, $parallelReuse['exit'], 'Parallel evidence reuse passes in a compatible worker environment.');
checkSame(2, $parallelReuse['json']['verification']['reused'] ?? null, 'Parallel evidence is reused by multiple persistent workers.');
checkSame('validation-reuse', $parallelReuse['json']['tests'][0]['evidenceStatus'] ?? null, 'Parallel reuse remains distinguishable.');
$parallelClone = cloneProject($clone);
putFile($parallelClone, 'tests/parallel-second.test.php', (string) file_get_contents($clone . '/tests/parallel-second.test.php'));
$parallelCrossCheckout = runJson($parallelClone, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--reuse-from=' . $parallelCommit,
    '--environment-fingerprint=parallel-contract',
]);
checkSame(2, $parallelCrossCheckout['json']['verification']['reused'] ?? null, 'Parallel evidence is reusable in an independent checkout.');
$parallelEnvironmentMismatch = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=other-contract']);
checkSame(2, $parallelEnvironmentMismatch['json']['verification']['missingEvidence'] ?? null, 'A different explicit environment identity invalidates parallel evidence.');

// Previous failures and incomplete history are enforced by parallel verification as well.
putFile($clone, 'src/Subject.php', subjectCode(41, 'parallel failing'));
$parallelFailure = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(1, $parallelFailure['exit'], 'The changed implementation fails in parallel verification.');
putFile($clone, 'src/Subject.php', subjectCode());
$parallelForced = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(2, $parallelForced['json']['verification']['forced'] ?? null, 'Previous failures force real execution in parallel verification.');
check(str_contains($parallelForced['stdout'], 'PASSED'), 'The parallel forced case really executes.');
$parallelAfterFailure = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(2, $parallelAfterFailure['json']['verification']['reused'] ?? null, 'Parallel evidence can be reused after the failure is cleared by execution.');
putFile($clone, '.kaly-tests/failed.json', json_encode([
    'version' => 2,
    'generation' => 10,
    'marker' => ['runId' => 'parallel-contract', 'reasons' => ['missing_results'], 'at' => gmdate('c')],
    'failed' => [],
    'planning' => [],
], JSON_PRETTY_PRINT) . "\n");
$parallelIncomplete = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(2, $parallelIncomplete['json']['verification']['forced'] ?? null, 'The incomplete marker forces all parallel evidence execution.');
checkSame(true, $parallelIncomplete['json']['verification']['reuseDisabled'] ?? null, 'The incomplete marker is explicit in parallel verification reporting.');
$parallelAfterIncomplete = runJson($clone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . $parallelCommit, '--environment-fingerprint=parallel-contract']);
checkSame(2, $parallelAfterIncomplete['json']['verification']['reused'] ?? null, 'A clean parallel run clears the incomplete marker and restores reuse.');

// When workers cannot establish one homogeneous execution environment, reuse is rejected and production writes nothing.
putFile($clone, 'heterogeneous-bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);

$workerTarget = $_SERVER['argv'][1] ?? '';

if (str_contains($workerTarget, 'worker-1')) {
    ini_set('serialize_precision', '1');
} elseif (str_contains($workerTarget, 'worker-2')) {
    ini_set('serialize_precision', '2');
}
PHP);
putFile($clone, 'stale-parallel.json', 'stale');
$heterogeneous = runJson($clone, [
    '--bootstrap=heterogeneous-bootstrap.php',
    '--workers=2',
    '--reuse-from=' . $parallelCommit,
    '--write-evidence=stale-parallel.json',
]);
checkSame(0, $heterogeneous['exit'], 'Heterogeneous workers fall back to real execution rather than failing the validation.');
check(str_contains($heterogeneous['stderr'], 'not homogeneous'), 'Heterogeneous worker evidence rejection is explicit.');
checkSame(0, $heterogeneous['json']['verification']['reused'] ?? null, 'Heterogeneous workers do not reuse evidence.');
check(str_contains($heterogeneous['stdout'], 'PASSED'), 'Heterogeneous workers really execute the cases.');
checkSame('stale', (string) file_get_contents($clone . '/stale-parallel.json'), 'Heterogeneous workers never overwrite evidence output.');
checkSame('worker-environment-heterogeneous-or-unverifiable', $heterogeneous['json']['verification']['disabledReason'] ?? null, 'Heterogeneous evidence fallback has a machine-readable reason.');
checkSame('not-written', $heterogeneous['json']['verification']['manifestStatus'] ?? null, 'Heterogeneous evidence fallback reports that this invocation wrote no manifest.');
unlink($clone . '/heterogeneous-bootstrap.php');

// A worker that exits before reporting its environment cannot attest evidence; surviving workers still execute and no evidence is written.
putFile($clone, 'crash-bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);

if (str_contains($_SERVER['argv'][1] ?? '', 'worker-2')) {
    exit(0);
}
PHP);
putFile($clone, 'crash-stale.json', 'stale');
$startupCrash = runJson($clone, [
    '--bootstrap=crash-bootstrap.php',
    '--workers=2',
    '--worker-timeout=5',
    '--write-evidence=crash-stale.json',
]);
checkSame(1, $startupCrash['exit'], 'A worker startup crash fails the run without hanging evidence verification.');
checkSame('stale', (string) file_get_contents($clone . '/crash-stale.json'), 'A worker startup crash never overwrites evidence output.');
$crashWorkers = $startupCrash['json']['workers'] ?? [];
checkSame(2, count($crashWorkers), 'The parallel report exposes the requested worker count.');
checkSame(1, count(array_filter($crashWorkers, static fn (array $worker): bool => ($worker['started'] ?? false) === true)), 'The parallel report exposes how many workers actually started.');
if (is_file($clone . '/.kaly-tests/failed.json')) {
    unlink($clone . '/.kaly-tests/failed.json');
}
unlink($clone . '/crash-bootstrap.php');

// The combined parallel workflow carries original provenance forward and reports mixed reused/executed results accurately.
putFile($clone, 'tests/parallel-third.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('third pure value', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
$parallelCombined = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--reuse-from=' . $parallelCommit,
    '--write-evidence=parallel-completed.json',
    '--trust-producer=ci-parallel',
    '--evidence-producer=ci-parallel-completion',
    '--environment-fingerprint=parallel-contract',
    '--events=parallel-events.ndjson',
]);
checkSame(0, $parallelCombined['exit'], 'The combined parallel evidence workflow passes.');
checkSame(2, $parallelCombined['json']['verification']['reused'] ?? null, 'The combined parallel workflow reuses compatible evidence.');
checkSame(1, $parallelCombined['json']['verification']['written'] ?? null, 'The combined parallel workflow writes only fresh evidence.');
checkSame(1, $parallelCombined['json']['totals']['assertions'] ?? null, 'The combined parallel report counts only fresh assertions in the execution total.');
$parallelCompleted = readJsonFile($clone . '/parallel-completed.json');
checkSame(3, count($parallelCompleted['cases'] ?? []), 'The parallel completed manifest covers reused and fresh cases.');
$parallelProducers = [];
foreach (($parallelCompleted['cases'] ?? []) as $caseRecords) {
    foreach ($caseRecords as $record) {
        $parallelProducers[] = $record['provenance']['producer'] ?? null;
    }
}
check(in_array('ci-parallel', $parallelProducers, true), 'Parallel carried-forward evidence retains the original producer.');
check(in_array('ci-parallel-completion', $parallelProducers, true), 'Parallel fresh evidence receives the current producer.');
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'parallel-completed.json', 'HEAD']);
$parallelMixedTrust = runJson($clone, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--reuse-from=' . head($clone),
    '--trust-producer=ci-parallel-completion',
    '--environment-fingerprint=parallel-contract',
]);
checkSame(1, $parallelMixedTrust['json']['verification']['reused'] ?? null, 'Parallel producer trust accepts evidence whose original producer is approved.');
checkSame(2, $parallelMixedTrust['json']['verification']['missingEvidence'] ?? null, 'Parallel producer trust rejects records from untrusted original producers.');
check(str_contains($parallelMixedTrust['stderr'], 'untrusted original producers'), 'Parallel mixed-producer rejection is explicit.');
$eventLines = file($clone . '/parallel-events.ndjson', FILE_IGNORE_NEW_LINES);
check(is_array($eventLines), 'Parallel evidence events can be read.');
$eventResults = [];
foreach ($eventLines ?: [] as $line) {
    $event = json_decode($line, true);
    if (is_array($event) && ($event['event'] ?? null) === 'case:result') {
        $eventResults[] = $event;
    }
}
checkSame(3, count($eventResults), 'Parallel events report reused and executed cases.');
$reusedEvents = array_values(array_filter($eventResults, static fn (array $event): bool => ($event['evidenceStatus'] ?? null) === 'validation-reuse'));
$executedEvents = array_values(array_filter($eventResults, static fn (array $event): bool => ($event['evidenceStatus'] ?? null) === 'executed'));
checkSame(2, count($reusedEvents), 'Parallel event stream keeps reused cases distinguishable.');
checkSame(1, count($executedEvents), 'Parallel event stream keeps fresh executions distinguishable.');
checkSame(0, $reusedEvents[0]['assertions'] ?? null, 'Reused parallel events do not claim fresh assertions.');
checkSame(1, $executedEvents[0]['assertions'] ?? null, 'Executed parallel events retain accurate assertion counts.');
unlink($clone . '/tests/parallel-third.test.php');
unlink($clone . '/tests/parallel-second.test.php');
$crossMode = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $parallelCommit]);
checkSame(1, $crossMode['json']['verification']['missingEvidence'] ?? null, 'Parallel evidence is not silently treated as sequential evidence.');

// Combining reuse and production carries original evidence forward and adds only fresh executions.
putFile($clone, 'tests/more.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('new dataset case', function (int $value, array $payload): void {
        \Kaly\Tests\expect($value)->toBe(42);
        \Kaly\Tests\expect($payload['ok'])->toBeTrue();
    })->withNamed('row', [42, ['ok' => true]])->reusable(\CacheFixture\Subject::class),
];
PHP);
$completionCommit = commitFiles($clone, ['tests/more.test.php'], 'add case');
$combined = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit, '--write-evidence=completed.json', '--evidence-producer=ci-b']);
checkSame(0, $combined['exit'], 'Combined verification and production passes.');
checkSame(1, $combined['json']['verification']['reused'] ?? null, 'Unchanged evidence is reused in combined mode.');
checkSame(1, $combined['json']['verification']['missingEvidence'] ?? null, 'The new case executes in combined mode.');
checkSame(1, $combined['json']['verification']['written'] ?? null, 'Only the fresh execution becomes new evidence.');
$completed = readJsonFile($clone . '/completed.json');
checkSame(2, count($completed['cases'] ?? []), 'The completed manifest covers both cases.');
$records = [];
$producers = [];
foreach (($completed['cases'] ?? []) as $caseRecords) {
    foreach ($caseRecords as $record) {
        $records[] = $record['provenance']['commit'] ?? null;
        $producers[] = $record['provenance']['producer'] ?? null;
    }
}
check(in_array($initialCommit, $records, true), 'Carried-forward evidence retains its original provenance commit.');
check(in_array($completionCommit, $records, true), 'Fresh evidence receives the current provenance commit.');
check(in_array('ci-a', $producers, true), 'Carried-forward evidence retains its original producer.');
check(in_array('ci-b', $producers, true), 'Fresh evidence receives the current producer.');
runGit($clone, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'completed.json', $completionCommit], false);
$mixedTrust = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $completionCommit, '--trust-producer=ci-a']);
checkSame(1, $mixedTrust['json']['verification']['reused'] ?? null, 'Producer trust accepts evidence whose original producer is approved.');
checkSame(1, $mixedTrust['json']['verification']['missingEvidence'] ?? null, 'Producer trust rejects records introduced by another original producer even when the manifest publisher differs.');
check(str_contains($mixedTrust['stderr'], 'untrusted original producers'), 'Mixed-producer rejection is explicit.');

$mergeVerification = new \Kaly\Tests\Validation\Verification(
    new \Kaly\Tests\Validation\ValidationFingerprinter($clone, 'bootstrap.php', null, 'sequential'),
    new \Kaly\Tests\Validation\VerificationStats(false),
);
$duplicateId = 'tests/duplicate.test.php::case';
$mergedDuplicates = $mergeVerification->mergeResults(
    [new \Kaly\Tests\Execution\TestResult($duplicateId, \Kaly\Tests\Execution\TestStatus::Passed)],
    [new \Kaly\Tests\Execution\TestResult($duplicateId, \Kaly\Tests\Execution\TestStatus::Passed)],
    [$duplicateId],
);
checkSame(2, count($mergedDuplicates), 'Merging reused and executed results does not overwrite duplicate ids.');
$duplicateRun = new \Kaly\Tests\Execution\RunResult($mergedDuplicates, [], 0.0, [], [], [$duplicateId]);
checkSame(false, $duplicateRun->isComplete(), 'Duplicate merged results still make the run incomplete.');

// Previous failures are really re-executed even when matching evidence exists again.
putFile($clone, 'src/Subject.php', subjectCode(41, 'failing'));
$failure = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $failure['exit'], 'The changed implementation fails.');
putFile($clone, 'src/Subject.php', subjectCode());
$forced = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $forced['json']['verification']['forced'] ?? null, 'A previous failure forces real execution.');
check(str_contains($forced['stdout'], 'PASSED'), 'The forced case really executes.');
$afterFailure = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(1, $afterFailure['json']['verification']['reused'] ?? null, 'Evidence can be reused after the failure is cleared by execution.');

// An incomplete marker disables reuse for that run, then a clean full run clears it.
putFile($clone, '.kaly-tests/failed.json', json_encode([
    'version' => 2,
    'generation' => 10,
    'marker' => ['runId' => 'contract', 'reasons' => ['missing_results'], 'at' => gmdate('c')],
    'failed' => [],
    'planning' => [],
], JSON_PRETTY_PRINT) . "\n");
$incomplete = runJson($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit]);
checkSame(2, $incomplete['json']['verification']['forced'] ?? null, 'The incomplete marker forces execution.');
checkSame(true, $incomplete['json']['verification']['reuseDisabled'] ?? null, 'The incomplete marker is explicit in verification reporting.');

// Evidence production rejects ambiguous or unusable output configuration.
$badProducer = runCli($clone, ['--bootstrap=bootstrap.php', '--write-evidence=x.json', '--evidence-producer=']);
checkSame(2, $badProducer['exit'], 'An empty evidence producer is rejected.');
$emptyEnvironment = runCli($clone, ['--bootstrap=bootstrap.php', '--reuse-from=' . $initialCommit, '--environment-fingerprint=']);
checkSame(2, $emptyEnvironment['exit'], 'An empty explicit environment fingerprint is rejected.');
$collision = runCli($clone, ['--bootstrap=bootstrap.php', '--write-evidence=same.json', '--json=same.json']);
checkSame(2, $collision['exit'], 'Evidence and JSON report paths cannot collide.');
$planWrite = runCli($clone, ['--bootstrap=bootstrap.php', '--plan', '--write-evidence=plan.json']);
checkSame(2, $planWrite['exit'], 'Evidence cannot be written without real execution in plan mode.');
$emptyEvidence = runJson($clone, ['--bootstrap=bootstrap.php', '--filter=/no-such-case/', '--write-evidence=empty.json']);
checkSame(0, $emptyEvidence['exit'], 'An empty filtered run can complete successfully.');
$emptyManifest = readJsonFile($clone . '/empty.json');
checkSame([], $emptyManifest['cases'] ?? null, 'An empty run writes an empty manifest instead of leaving a stale artifact.');
putFile($clone, 'stale.json', 'stale');
$missingInventory = runCli($clone, ['--bootstrap=bootstrap.php', '--tests=missing-tests', '--write-evidence=stale.json']);
checkSame(2, $missingInventory['exit'], 'A missing test inventory is a configuration error before evidence writing.');
checkSame('stale', (string) file_get_contents($clone . '/stale.json'), 'A failed inventory does not overwrite an existing evidence artifact.');

// Injected resources remain ineligible for evidence.
$resourceRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('uses resource', function (\CacheFixture\Subject $subject): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($resourceRoot, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

return \Kaly\Tests\Resource\ResourceDefinitions::create()
    ->factory(\CacheFixture\Subject::class, static fn (): \CacheFixture\Subject => new \CacheFixture\Subject());
PHP);
runGit($resourceRoot, ['add', 'tests/resources.php']);
runGit($resourceRoot, ['-c', 'user.name=Probe', '-c', 'user.email=probe@example.com', 'commit', '-qm', 'resources']);
$resourceWrite = runJson($resourceRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json']);
checkSame(1, $resourceWrite['json']['verification']['ineligible'] ?? null, 'Injected resources are ineligible.');
checkSame(0, $resourceWrite['json']['verification']['written'] ?? null, 'Injected resources produce no evidence.');

// A parallel input mutation invalidates only the affected fresh success instead of publishing unstable evidence.
$mutationRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('mutates dependency input', function (): void {
        $path = dirname(__DIR__) . '/src/MutableInput.php';
        file_put_contents($path, str_replace('return 42;', 'return 42; // mutated', (string) file_get_contents($path)));
        \Kaly\Tests\expect(\CacheFixture\MutableInput::value())->toBe(42);
    })->reusable(\CacheFixture\MutableInput::class),
];
PHP);
putFile($mutationRoot, 'src/MutableInput.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class MutableInput
{
    public static function value(): int
    {
        return 42;
    }
}
PHP);
putFile($mutationRoot, 'tests/mutation-second.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('second mutation witness', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
$mutationWrite = runJson($mutationRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $mutationWrite['exit'], 'The mutation probe itself passes.');
checkSame(1, $mutationWrite['json']['verification']['unstable'] ?? null, 'Parallel input mutation is detected for affected evidence.');
checkSame(1, $mutationWrite['json']['verification']['written'] ?? null, 'Stable parallel evidence is still written.');
$mutationManifest = readJsonFile($mutationRoot . '/evidence.json');
checkSame(1, count($mutationManifest['cases'] ?? []), 'Mutated parallel executions leave only stable cases attested.');

// A failed parallel validation never overwrites a pre-existing evidence artifact.
$failingRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('failing reusable case', function (): void {
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(41);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($failingRoot, 'stale.json', 'stale');
$failingWrite = runJson($failingRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=stale.json']);
checkSame(1, $failingWrite['exit'], 'A failing parallel validation fails.');
check(str_contains($failingWrite['stderr'], 'evidence was not written'), 'Failed parallel evidence production is explicit.');
checkSame('stale', (string) file_get_contents($failingRoot . '/stale.json'), 'A failed parallel validation never overwrites evidence output.');


// A worker that reconstructs different dataset arguments must not attest the supervisor fingerprint.
$datasetRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('environment dependent dataset', function (int $value): void {
        \Kaly\Tests\expect($value)->toBe(2);
    })->with(['value' => KALY_FIXTURE_DATASET_VALUE])->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($datasetRoot, 'dataset-bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);

$isWorker = str_contains($_SERVER['argv'][1] ?? '', 'worker-');
define('KALY_FIXTURE_DATASET_VALUE', $isWorker ? 2 : 1);
PHP);
commitFiles($datasetRoot, ['dataset-bootstrap.php', 'tests/evidence.test.php'], 'dataset mismatch probe');
putFile($datasetRoot, 'dataset-stale.json', 'stale');
$datasetMismatch = runJson($datasetRoot, ['--bootstrap=dataset-bootstrap.php', '--workers=2', '--write-evidence=dataset-stale.json']);
checkSame(1, $datasetMismatch['exit'], 'A supervisor/worker dataset mismatch makes evidence production fail closed.');
check(str_contains($datasetMismatch['stderr'] . $datasetMismatch['stdout'], 'dataset fingerprint'), 'A supervisor/worker dataset mismatch is explicit.');
checkSame(1, $datasetMismatch['json']['verification']['unstable'] ?? null, 'A supervisor/worker dataset mismatch is counted as unstable attestation input.');
checkSame(0, $datasetMismatch['json']['verification']['written'] ?? null, 'A supervisor/worker dataset mismatch writes no evidence record.');
checkSame('stale', (string) file_get_contents($datasetRoot . '/dataset-stale.json'), 'A supervisor/worker dataset mismatch never overwrites evidence output.');

// Mutable PHP configuration changed by a case invalidates evidence for the worker run.
$environmentDriftRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('changes mutable environment', function (): void {
        ini_set('serialize_precision', '17');
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),

    \Kaly\Tests\test('subsequent reusable case sees drift', function (): void {
        \Kaly\Tests\expect(ini_get('serialize_precision'))->toBe('17');
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($environmentDriftRoot, 'drift-stale.json', 'stale');
$environmentDrift = runJson($environmentDriftRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=drift-stale.json']);
checkSame(1, $environmentDrift['exit'], 'Mutable worker environment drift fails evidence-enabled execution closed.');
check(str_contains($environmentDrift['stderr'] . $environmentDrift['stdout'], 'Mutable worker environment'), 'Mutable worker environment drift is explicit.');
checkSame(2, $environmentDrift['json']['totals']['passed'] ?? null, 'The subsequent reusable case really executes under the changed mutable setting.');
checkSame('worker-environment-drift', $environmentDrift['json']['verification']['disabledReason'] ?? null, 'Mutable environment drift has a machine-readable evidence-disabled reason.');
checkSame('not-written', $environmentDrift['json']['verification']['manifestStatus'] ?? null, 'Mutable environment drift reports that no manifest was written.');
checkSame('stale', (string) file_get_contents($environmentDriftRoot . '/drift-stale.json'), 'Mutable worker environment drift never overwrites evidence output.');

// A reused case accepted before dispatch cannot make the run successful when drift is detected in the worker.
$driftReuseRoot = makeGitProject();
$driftReuseWrite = runJson($driftReuseRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $driftReuseWrite['exit'], 'The drift-reuse baseline production passes.');
runGit($driftReuseRoot, ['notes', '--ref=kaly-tests', 'add', '-f', '-F', 'evidence.json', 'HEAD']);
putFile($driftReuseRoot, 'tests/mutation.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('non-reusable mutable environment change', function (): void {
        ini_set('serialize_precision', '17');
        \Kaly\Tests\expect(\CacheFixture\Subject::value())->toBe(42);
    }),
];
PHP);
putFile($driftReuseRoot, 'drift-reuse-stale.json', 'stale');
$driftReuse = runJson($driftReuseRoot, [
    '--bootstrap=bootstrap.php',
    '--workers=2',
    '--reuse-from=HEAD',
    '--write-evidence=drift-reuse-stale.json',
]);
checkSame(1, $driftReuse['exit'], 'Detected worker drift makes a run with accepted reuse unsuccessful.');
checkSame(1, $driftReuse['json']['verification']['reused'] ?? null, 'The compatible case was accepted for reuse before worker drift was detected.');
checkSame('worker-environment-drift', $driftReuse['json']['verification']['disabledReason'] ?? null, 'Targeted reuse with drift has a machine-readable evidence-disabled reason.');
checkSame('stale', (string) file_get_contents($driftReuseRoot . '/drift-reuse-stale.json'), 'Targeted reuse with drift never overwrites evidence output.');

// A worker may load version A before the supervisor fingerprints version B; the startup window disables evidence conservatively.
$startupMutationRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('startup mutation witness', function (): void {
        \Kaly\Tests\expect(\CacheFixture\MutableInput::value())->toBe(42);
    })->reusable(\CacheFixture\MutableInput::class),
];
PHP);
putFile($startupMutationRoot, 'src/MutableInput.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class MutableInput
{
    public static function value(): int
    {
        return 42;
    }
}
PHP);
putFile($startupMutationRoot, 'startup-bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);

if (str_contains($_SERVER['argv'][1] ?? '', 'worker-1')) {
    require_once __DIR__ . '/src/MutableInput.php';
    $path = __DIR__ . '/src/MutableInput.php';
    file_put_contents($path, str_replace('return 42;', 'return 42; // changed before fingerprinting', (string) file_get_contents($path)));
}
PHP);
commitFiles($startupMutationRoot, ['src/MutableInput.php', 'startup-bootstrap.php', 'tests/evidence.test.php'], 'startup mutation probe');
putFile($startupMutationRoot, 'startup-stale.json', 'stale');
$startupMutation = runJson($startupMutationRoot, ['--bootstrap=startup-bootstrap.php', '--workers=2', '--write-evidence=startup-stale.json']);
checkSame(0, $startupMutation['exit'], 'Startup input mutation falls back to real execution rather than failing the validation.');
check(str_contains($startupMutation['stderr'], 'changed during parallel worker startup'), 'Startup input mutation evidence rejection is explicit.');
checkSame('input-mutated-before-verification', $startupMutation['json']['verification']['disabledReason'] ?? null, 'Startup input mutation has a machine-readable evidence-disabled reason.');
checkSame(0, $startupMutation['json']['verification']['reused'] ?? null, 'Startup input mutation does not reuse evidence.');
checkSame(0, $startupMutation['json']['verification']['written'] ?? null, 'Startup input mutation writes no evidence.');
checkSame('not-written', $startupMutation['json']['verification']['manifestStatus'] ?? null, 'Startup input mutation reports that no manifest was written.');
checkSame('stale', (string) file_get_contents($startupMutationRoot . '/startup-stale.json'), 'Startup input mutation never overwrites evidence output.');

// Worker cleanup failure is runtime evidence that the invocation is incomplete, so publication is refused.
$cleanupRoot = makeGitProject();
putFile($cleanupRoot, 'src/BadResource.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace CacheFixture;

final class BadResource
{
}
PHP);
putFile($cleanupRoot, 'tests/resources.php', <<<'PHP'
<?php
declare(strict_types=1);

return \Kaly\Tests\Resource\ResourceDefinitions::create()
    ->factory(
        \CacheFixture\BadResource::class,
        static fn (): \CacheFixture\BadResource => new \CacheFixture\BadResource(),
        static function (): void {
            throw new \RuntimeException('intentional cleanup failure');
        },
    );
PHP);
putFile($cleanupRoot, 'tests/cleanup.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('resource cleanup failure', function (\CacheFixture\BadResource $resource): void {
        \Kaly\Tests\expect($resource)->toBeInstanceOf(\CacheFixture\BadResource::class);
    }),
];
PHP);
commitFiles($cleanupRoot, ['src/BadResource.php', 'tests/resources.php', 'tests/cleanup.test.php'], 'cleanup failure probe');
putFile($cleanupRoot, 'cleanup-stale.json', 'stale');
$cleanupFailure = runJson($cleanupRoot, ['--bootstrap=bootstrap.php', '--resources=tests/resources.php', '--workers=2', '--write-evidence=cleanup-stale.json']);
checkSame(1, $cleanupFailure['exit'], 'Worker cleanup failure fails the parallel validation run.');
check(str_contains($cleanupFailure['stderr'] . $cleanupFailure['stdout'], 'intentional cleanup failure'), 'Worker cleanup failure remains visible.');
checkSame('stale', (string) file_get_contents($cleanupRoot . '/cleanup-stale.json'), 'Worker cleanup failure never overwrites evidence output.');
checkSame('not-written', $cleanupFailure['json']['verification']['manifestStatus'] ?? null, 'Worker cleanup failure reports that no manifest was written.');


// Explicit file dependencies participate in portable evidence without becoming implicit reuse eligibility.
$fileDependencyRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('renders declared template', function (): void {
        $contents = file_get_contents(dirname(__DIR__) . '/templates/invite.txt');
        \Kaly\Tests\expect(trim((string) $contents))->toBe('hello');
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates/invite.txt'),

    \Kaly\Tests\test('reads declared json fixture', function (): void {
        $data = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/payload.json'), true);
        \Kaly\Tests\expect($data['message'] ?? null)->toBe('hello');
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('fixtures/payload.json'),
];
PHP);
putFile($fileDependencyRoot, 'templates/invite.txt', "hello
");
putFile($fileDependencyRoot, 'fixtures/payload.json', '{"message":"hello"}' . "
");
commitFiles($fileDependencyRoot, ['templates/invite.txt', 'fixtures/payload.json', 'tests/evidence.test.php'], 'file dependencies');
$fileDependencyWrite = runJson($fileDependencyRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $fileDependencyWrite['exit'], 'File dependency evidence production passes.');
checkSame(2, $fileDependencyWrite['json']['verification']['written'] ?? null, 'Both file-dependent reusable cases produce evidence.');
publishEvidence($fileDependencyRoot);
$fileDependencyClone = cloneProject($fileDependencyRoot);
$fileDependencyReuse = runJson($fileDependencyClone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . head($fileDependencyRoot)]);
checkSame(0, $fileDependencyReuse['exit'], 'File dependency evidence reuse passes in an independent checkout.');
checkSame(2, $fileDependencyReuse['json']['verification']['reused'] ?? null, 'Declared file dependencies remain portable across checkouts.');
putFile($fileDependencyClone, 'notes.txt', 'unrelated');
$unrelatedFileChange = runJson($fileDependencyClone, ['--bootstrap=bootstrap.php', '--workers=2', '--reuse-from=' . head($fileDependencyRoot)]);
checkSame(2, $unrelatedFileChange['json']['verification']['reused'] ?? null, 'An unrelated file change does not invalidate declared file evidence.');
putFile($fileDependencyClone, 'templates/invite.txt', "goodbye
");
$templateChange = runJson($fileDependencyClone, ['--bootstrap=bootstrap.php', '--workers=2', '--no-failed-history', '--reuse-from=' . head($fileDependencyRoot)]);
checkSame(1, $templateChange['exit'], 'A changed template executes and fails against the old fixture expectation.');
checkSame(1, $templateChange['json']['verification']['missingEvidence'] ?? null, 'Changing a template invalidates exactly its dependent evidence.');
checkSame(1, $templateChange['json']['verification']['reused'] ?? null, 'Changing a template leaves unrelated JSON evidence reusable.');
putFile($fileDependencyClone, 'templates/invite.txt', "hello
");
putFile($fileDependencyClone, 'fixtures/payload.json', '{"message":"goodbye"}' . "
");
$jsonFixtureChange = runJson($fileDependencyClone, ['--bootstrap=bootstrap.php', '--workers=2', '--no-failed-history', '--reuse-from=' . head($fileDependencyRoot)]);
checkSame(1, $jsonFixtureChange['exit'], 'A changed JSON fixture executes and fails against the old fixture expectation.');
checkSame(1, $jsonFixtureChange['json']['verification']['missingEvidence'] ?? null, 'Changing a JSON fixture invalidates exactly its dependent evidence.');
checkSame(1, $jsonFixtureChange['json']['verification']['reused'] ?? null, 'Changing a JSON fixture leaves unrelated template evidence reusable.');

// Declared file mutation during execution prevents attestation.
$fileMutationRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('mutates declared file input', function (): void {
        $path = dirname(__DIR__) . '/fixtures/mutable.txt';
        \Kaly\Tests\expect(trim((string) file_get_contents($path)))->toBe('hello');
        file_put_contents($path, "hello
mutated
");
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('fixtures/mutable.txt'),
];
PHP);
putFile($fileMutationRoot, 'fixtures/mutable.txt', "hello
");
commitFiles($fileMutationRoot, ['fixtures/mutable.txt', 'tests/evidence.test.php'], 'mutable file dependency');
$fileMutation = runJson($fileMutationRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $fileMutation['exit'], 'The file mutation probe itself passes.');
checkSame(1, $fileMutation['json']['verification']['unstable'] ?? null, 'Declared file mutation during execution is detected.');
checkSame(0, $fileMutation['json']['verification']['written'] ?? null, 'A mutated declared file produces no evidence.');

// Replacing a directory during execution changes the logical-to-physical resolution even if the original file remains unchanged.
$resolutionMutationRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('changes dependency path resolution', function (): void {
        $root = dirname(__DIR__);
        \Kaly\Tests\expect(trim((string) file_get_contents($root . '/deps/a/value.txt')))->toBe('hello');
        rename($root . '/deps/a', $root . '/deps/moved');
        if (!symlink('moved', $root . '/deps/a')) {
            mkdir($root . '/deps/a');
            file_put_contents($root . '/deps/a/value.txt', "goodbye\n");
        }
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('deps/a/value.txt'),
];
PHP);
putFile($resolutionMutationRoot, 'deps/a/value.txt', "hello
");
commitFiles($resolutionMutationRoot, ['deps/a/value.txt', 'tests/evidence.test.php'], 'resolution mutation probe');
$resolutionMutation = runJson($resolutionMutationRoot, ['--bootstrap=bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $resolutionMutation['exit'], 'The path resolution mutation probe itself passes.');
checkSame(1, $resolutionMutation['json']['verification']['unstable'] ?? null, 'A changed logical-to-physical dependency resolution is detected.');
checkSame(0, $resolutionMutation['json']['verification']['written'] ?? null, 'A dependency whose resolution changes produces no evidence.');
if (is_link($resolutionMutationRoot . '/deps/a')) {
    unlink($resolutionMutationRoot . '/deps/a');
}

// A declared non-PHP input mutated in the parallel startup window disables evidence conservatively.
$startupFileMutationRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('startup file mutation witness', function (): void {
        \Kaly\Tests\expect(trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/startup.txt')))->toBe('hello');
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('fixtures/startup.txt'),
];
PHP);
putFile($startupFileMutationRoot, 'fixtures/startup.txt', "hello
");
putFile($startupFileMutationRoot, 'startup-bootstrap.php', <<<'PHP'
<?php
declare(strict_types=1);

$loader = new \Composer\Autoload\ClassLoader();
$loader->addPsr4('CacheFixture\\', __DIR__ . '/src/');
$loader->register(true);

if (str_contains($_SERVER['argv'][1] ?? '', 'worker-1')) {
    file_put_contents(__DIR__ . '/fixtures/startup.txt', "hello\n\n");
}
PHP);
commitFiles($startupFileMutationRoot, ['fixtures/startup.txt', 'startup-bootstrap.php', 'tests/evidence.test.php'], 'startup file mutation probe');
$startupFileMutation = runJson($startupFileMutationRoot, ['--bootstrap=startup-bootstrap.php', '--workers=2', '--write-evidence=evidence.json']);
checkSame(0, $startupFileMutation['exit'], 'Declared file startup mutation falls back to real execution.');
checkSame('input-mutated-before-verification', $startupFileMutation['json']['verification']['disabledReason'] ?? null, 'Declared file startup mutation has a machine-readable evidence-disabled reason.');
checkSame(0, $startupFileMutation['json']['verification']['written'] ?? null, 'Declared file startup mutation writes no evidence.');

// Numeric file names stay strings, and repeated normalized declarations collapse to one portable input.
$numericFileRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('numeric file dependency', function (): void {
        \Kaly\Tests\expect(trim((string) file_get_contents(dirname(__DIR__) . '/123')))->toBe('numeric');
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('123', './123', '123'),
];
PHP);
putFile($numericFileRoot, '123', "numeric
");
commitFiles($numericFileRoot, ['123', 'tests/evidence.test.php'], 'numeric file dependency');
$numericFileWrite = runJson($numericFileRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json']);
checkSame(0, $numericFileWrite['exit'], 'A numeric file dependency does not fail fingerprinting.');
checkSame(1, $numericFileWrite['json']['verification']['written'] ?? null, 'Repeated normalized file dependency declarations still produce exactly one case evidence entry.');
publishEvidence($numericFileRoot);
$numericFileClone = cloneProject($numericFileRoot);
$numericFileReuse = runJson($numericFileClone, ['--bootstrap=bootstrap.php', '--reuse-from=' . head($numericFileRoot)]);
checkSame(1, $numericFileReuse['json']['verification']['reused'] ?? null, 'Repeated normalized file dependency declarations preserve a reusable portable fingerprint.');

// Missing and escaping file dependencies are safe evidence misses while real execution continues.
$missingFileRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('missing declared file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('fixtures/missing.txt'),

    \Kaly\Tests\test('escaping declared file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('../outside.txt'),

    \Kaly\Tests\test('parent segment declared file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates/../present.txt'),

    \Kaly\Tests\test('directory declared as file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates'),

    \Kaly\Tests\test('absolute declared file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('/tmp/outside.txt'),

    \Kaly\Tests\test('windows absolute declared file', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('C:/outside.txt'),

    \Kaly\Tests\test('file dependency without reuse opt-in', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->dependsOnFiles('templates/present.txt'),
];
PHP);
putFile($missingFileRoot, 'templates/present.txt', "present
");
commitFiles($missingFileRoot, ['templates/present.txt', 'tests/evidence.test.php'], 'invalid file dependencies');
$missingFile = runJson($missingFileRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json']);
checkSame(0, $missingFile['exit'], 'Missing or escaping file dependencies still really execute successfully.');
checkSame(6, $missingFile['json']['verification']['ineligible'] ?? null, 'Missing, escaping, parent-segment, directory and absolute file dependencies are ineligible.');
checkSame(0, $missingFile['json']['verification']['written'] ?? null, 'Missing or escaping file dependencies produce no evidence.');
$missingFileOrdinary = runJson($missingFileRoot, ['--bootstrap=bootstrap.php', '--workers=2']);
checkSame(0, $missingFileOrdinary['exit'], 'Ordinary parallel execution ignores missing declared evidence files.');
checkSame(null, $missingFileOrdinary['json']['verification'] ?? null, 'Ordinary execution without evidence performs no dependency verification.');

// Symlinks are conservatively ineligible even when their target stays inside the project.
$symlinkTarget = $missingFileRoot . '/templates/present.txt';
$insideLink = $missingFileRoot . '/templates/present-link.txt';
$outsideTarget = $missingFileRoot . '-outside.txt';
$outsideLink = $missingFileRoot . '/outside-link.txt';
file_put_contents($outsideTarget, 'outside');
$insideSymlink = function_exists('symlink') && symlink($symlinkTarget, $insideLink);
$outsideSymlink = function_exists('symlink') && symlink($outsideTarget, $outsideLink);
$linkDirectory = $missingFileRoot . '/templates/linkdir';
mkdir($missingFileRoot . '/templates/realdir');
file_put_contents($missingFileRoot . '/templates/realdir/value.txt', 'inside');
$directorySymlink = function_exists('symlink') && symlink('realdir', $linkDirectory);

if ($insideSymlink && $outsideSymlink && $directorySymlink) {
    putFile($missingFileRoot, 'tests/symlink.test.php', <<<'PHP'
<?php
declare(strict_types=1);

return [
    \Kaly\Tests\test('inside symlink dependency', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates/present-link.txt'),

    \Kaly\Tests\test('outside symlink dependency', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('outside-link.txt'),

    \Kaly\Tests\test('intermediate symlink directory dependency', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates/linkdir/value.txt'),

    \Kaly\Tests\test('symlink traversal with parent segment', function (): void {
        \Kaly\Tests\expect(true)->toBeTrue();
    })->reusable(\CacheFixture\Subject::class)->dependsOnFiles('templates/linkdir/../present.txt'),
];
PHP);
    $symlinkRun = runJson($missingFileRoot, ['--bootstrap=bootstrap.php', '--write-evidence=symlink-evidence.json']);
    checkSame(0, $symlinkRun['json']['verification']['written'] ?? null, 'A symlink resolving inside the project is not fingerprinted as a regular file.');
    checkSame(10, $symlinkRun['json']['verification']['ineligible'] ?? null, 'File, intermediate-directory and parent-segment symlinks add exactly four ineligible cases to the six existing invalid dependencies.');
}

if (is_link($insideLink)) {
    unlink($insideLink);
}

if (is_link($outsideLink)) {
    unlink($outsideLink);
}

if (is_link($linkDirectory)) {
    unlink($linkDirectory);
}

if (is_file($outsideTarget)) {
    unlink($outsideTarget);
}

// Merely reading a file is not a dependency declaration; undeclared mutation does not invalidate evidence.
$undeclaredFileRoot = makeGitProject(<<<'PHP'
return [
    \Kaly\Tests\test('reads undeclared file', function (): void {
        \Kaly\Tests\expect(trim((string) file_get_contents(dirname(__DIR__) . '/templates/value.txt')))->toBe('hello');
    })->reusable(\CacheFixture\Subject::class),
];
PHP);
putFile($undeclaredFileRoot, 'templates/value.txt', "hello
");
commitFiles($undeclaredFileRoot, ['templates/value.txt', 'tests/evidence.test.php'], 'undeclared file input');
$undeclaredWrite = runJson($undeclaredFileRoot, ['--bootstrap=bootstrap.php', '--write-evidence=evidence.json']);
checkSame(0, $undeclaredWrite['exit'], 'Undeclared file baseline production passes.');
publishEvidence($undeclaredFileRoot);
putFile($undeclaredFileRoot, 'templates/value.txt', "changed
");
$undeclaredReuse = runJson($undeclaredFileRoot, ['--bootstrap=bootstrap.php', '--reuse-from=' . head($undeclaredFileRoot)]);
checkSame(1, $undeclaredReuse['json']['verification']['reused'] ?? null, 'Undeclared file reads do not implicitly join the evidence boundary.');

echo 'Validation contract harness completed (' . ValidationHarnessState::$checks . " checks).\n";
