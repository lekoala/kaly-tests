<?php

declare(strict_types=1);

/**
 * Independent CLI contract for targeted mutation proofs.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Harness.php';

echo "Mutation contract harness running.\n";

function mutationProject(string $prefix, bool $strong): array
{
    $root = makeTempDir($prefix);
    $newline = $strong ? "\r\n" : "\n";
    $source = '<?php' . $newline
        . $newline
        . 'declare(strict_types=1);' . $newline
        . $newline
        . 'function isPremium(int $amount): bool' . $newline
        . '{' . $newline
        . '    return $amount >= 100;' . $newline
        . '}' . $newline;

    putFile($root, 'src/Price.php', $source);

    $assertions = $strong
        ? <<<'PHP'
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
            PHP
        : <<<'PHP'
            expect(isPremium(100))->toBeTrue();
            PHP;

    putFile($root, 'tests/price.test.php', <<<PHP
        <?php

        declare(strict_types=1);

        use function Kaly\\Tests\\expect;
        use function Kaly\\Tests\\test;

        require_once dirname(__DIR__) . '/src/Price.php';

        return [
            test('boundary', function (): void {
        {$assertions}
            }),
        ];
        PHP);
    mutationGit($root, ['init', '--quiet']);
    // Fixture line endings are intentional byte sequences, independent of the
    // host platform's automatic Git conversion policy.
    mutationGit($root, ['config', 'core.autocrlf', 'false']);
    mutationStage($root);

    return [$root, $source];
}

/**
 * @param list<string> $args
 * @param array<string, string> $environment
 */
function mutationGit(string $root, array $args, array $environment = []): void
{
    $result = runProcess(array_merge(['git', '-C', $root], $args), $root, $environment);
    checkSame(0, $result['exit'], 'The Git fixture command succeeds: ' . implode(' ', $args));
}

/** Only the mutation target is staged, so report-path checks keep seeing untracked files. */
function mutationStage(string $root): void
{
    mutationGit($root, ['add', 'src/Price.php']);
}

/**
 * @param list<string> $args
 * @param array<string, string> $environment
 */
function mutationCli(string $root, array $args, array $environment = []): array
{
    return runProcess(array_merge(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests'],
        $args,
    ), $root, $environment);
}

function mutationProcessExists(int $pid): bool
{
    if (PHP_OS_FAMILY === 'Windows') {
        $process = proc_open(
            ['tasklist', '/FI', 'PID eq ' . $pid, '/FO', 'CSV', '/NH'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            return false;
        }

        $output = (string) stream_get_contents($pipes[1]);

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        proc_close($process);

        return str_contains($output, ',"' . $pid . '",');
    }

    $process = proc_open(
        ['ps', '-p', (string) $pid, '-o', 'stat='],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );

    if (is_resource($process) && isset($pipes[1]) && is_resource($pipes[1])) {
        $state = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($process);

        if ($state !== '') {
            return !str_starts_with($state, 'Z');
        }
    } elseif (is_resource($process)) {
        proc_close($process);
    }

    $process = proc_open(
        ['kill', '-0', (string) $pid],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );

    if (!is_resource($process)) {
        return false;
    }

    return proc_close($process) === 0;
}

function mutationStopProcess(int $pid): void
{
    $command = PHP_OS_FAMILY === 'Windows'
        ? ['taskkill', '/F', '/PID', (string) $pid]
        : ['kill', '-KILL', (string) $pid];
    $process = proc_open(
        $command,
        [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
        $pipes,
    );

    if (is_resource($process)) {
        proc_close($process);
    }
}

[$strongRoot, $strongSource] = mutationProject('kaly-mutation-strong-', true);
$strong = mutationCli($strongRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--require-detected',
    '--json=proof.json',
]);

checkSame(0, $strong['exit'], 'Detected mutations still produce a successful proof command.');
checkSame('', $strong['stderr'], 'A successful mutation proof does not emit PHP warnings.');
checkContains('Baseline · 1 tests', $strong['stdout'], 'The baseline test count is reported.');
checkContains('3/3 mutations detected', $strong['stdout'], 'A strict boundary test detects every comparison mutation.');
checkContains('VERIFIED', $strong['stdout'], 'Source restoration is verified.');
checkContains('Detection requirement' . "\n" . 'SATISFIED', $strong['stdout'], 'A fully detected proof satisfies the strict regression mode.');
checkSame($strongSource, file_get_contents($strongRoot . '/src/Price.php'), 'Mutation restores the original source byte for byte.');
$document = readJson($strongRoot . '/proof.json');
checkSame('mutation-proof', $document['kind'] ?? null, 'The JSON report uses the mutation-proof kind.');
checkSame(3, $document['summary']['detected'] ?? null, 'The JSON summary counts detected mutations.');
checkSame('verified', $document['restoration'] ?? null, 'The JSON report records verified restoration.');
checkSame(true, $document['successful'] ?? null, 'The JSON report records strict proof success.');

$filteredComposition = mutationCli($strongRoot, [
    'mutate', 'src/Price.php:7',
    '--filter=boundary',
    '--without=missing',
    '--require-detected',
]);
checkSame(0, $filteredComposition['exit'], 'A filtered mutation scope composes with resource constraints.');
checkContains('3/3 mutations detected', $filteredComposition['stdout'], 'A resource-constrained filtered mutation proof executes normally.');

[$weakRoot] = mutationProject('kaly-mutation-weak-', false);
$weak = mutationCli($weakRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(0, $weak['exit'], 'An undetected mutation is evidence, not a proof infrastructure failure.');
checkContains('UNDETECTED', $weak['stdout'], 'A weak boundary test exposes an undetected mutation.');
checkContains('2/3 mutations detected', $weak['stdout'], 'Detected and surviving mutations are counted without a score.');

$strictWeak = mutationCli($weakRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--require-detected',
]);

checkSame(1, $strictWeak['exit'], 'Strict regression mode fails when a generated mutation survives.');
checkContains('Detection requirement' . "\n" . 'FAILED', $strictWeak['stdout'], 'Strict regression mode explains the failed detection requirement.');

[$riskyRoot] = mutationProject('kaly-mutation-risky-', false);
putFile($riskyRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('no behavioral assertion', function (): void {
            isPremium(100);
        }),
    ];
    PHP);
$risky = mutationCli($riskyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(1, $risky['exit'], 'A risky assertion-free test cannot produce a false proof.');
checkContains('risky cases without assertions', $risky['stdout'], 'The risky proof invalidation is explicit.');

[$collisionRoot] = mutationProject('kaly-mutation-id-collision-', true);
putFile($collisionRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('collision', function (int $amount, bool $expected): void {
            expect(isPremium($amount))->toBe($expected);
        })
            ->withNamed("case\x80", ['amount' => 100, 'expected' => true])
            ->withNamed("case\x81", ['amount' => 99, 'expected' => false]),
    ];
    PHP);
$collision = mutationCli($collisionRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);
checkSame(1, $collision['exit'], 'Colliding substituted case identities invalidate a mutation proof.');
checkContains('duplicate test case identities', $collision['stdout'], 'The duplicate case-identity invalidation is explicit.');

[$failingRoot] = mutationProject('kaly-mutation-failing-', false);
putFile($failingRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('baseline failure', function (): void {
            expect(isPremium(100))->toBeFalse();
        }),
    ];
    PHP);
$failingSource = file_get_contents($failingRoot . '/src/Price.php');
$failing = mutationCli($failingRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(1, $failing['exit'], 'A failing baseline invalidates the proof.');
checkContains('Baseline · 1 tests', $failing['stdout'], 'The invalid baseline is still reported.');
checkContains('Final baseline', $failing['stdout'], 'The report states that the final baseline was not reached.');
checkContains('NOT RUN', $failing['stdout'], 'Mutations are not evaluated after a failing baseline.');
checkSame($failingSource, file_get_contents($failingRoot . '/src/Price.php'), 'A failing baseline leaves the source untouched.');


[$interruptRoot, $interruptSource] = mutationProject('kaly-mutation-interrupt-', true);
putFile($interruptRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('slow boundary', function (): void {
            $mutated = !str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Price.php'), '>= 100');
            file_put_contents(__DIR__ . '/' . ($mutated ? 'mutant' : 'baseline') . '.pid', (string) getmypid());
            usleep(500000);
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
        }),
    ];
    PHP);
/**
 * Starts a slow proof and interrupts it while the source file is mutated.
 *
 * @return int Exit code reported for the interrupted process
 */
function mutationInterrupt(string $root, string $source, int $signal): int
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests', 'mutate', 'src/Price.php:7', 'tests/price.test.php'],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes,
        $root,
    );
    check(is_resource($process), 'The proof process to interrupt can start.');

    foreach (['baseline.pid', 'mutant.pid'] as $pidFile) {
        if (is_file($root . '/tests/' . $pidFile)) {
            unlink($root . '/tests/' . $pidFile);
        }
    }

    $observedMutation = false;

    for ($i = 0; $i < 1000; $i++) {
        $current = file_get_contents($root . '/src/Price.php');

        if (is_string($current) && $current !== $source && is_file($root . '/tests/mutant.pid')) {
            $observedMutation = true;
            break;
        }

        usleep(5000);
    }

    check($observedMutation, 'The interrupted process reaches a real mutated test process.');
    proc_terminate($process, $signal);
    $exit = proc_close($process);
    // The orphaned test run still reads the fixture for a moment.
    usleep(600000);

    return $exit;
}

mutationInterrupt($interruptRoot, $interruptSource, 9);
$interruptedContents = file_get_contents($interruptRoot . '/src/Price.php');
check($interruptedContents !== $interruptSource, 'A killed proof leaves its mutation in the workspace.');
$afterInterruption = mutationCli($interruptRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);
checkSame(2, $afterInterruption['exit'], 'A leftover mutation blocks the next proof.');
checkContains('an interrupted proof may have left a mutation', $afterInterruption['stderr'], 'The refusal warns about a leftover mutation before suggesting to stage it.');
checkSame($interruptedContents, file_get_contents($interruptRoot . '/src/Price.php'), 'The refused proof leaves the source untouched.');
mutationGit($interruptRoot, ['checkout', '--', 'src/Price.php']);
checkSame($interruptSource, file_get_contents($interruptRoot . '/src/Price.php'), 'Git restores the original source after a hard interruption.');

if (function_exists('pcntl_async_signals')) {
    mutationInterrupt($interruptRoot, $interruptSource, SIGINT);
    checkSame($interruptSource, file_get_contents($interruptRoot . '/src/Price.php'), 'Ctrl-C restores the original source.');
    $mutantPid = (int) file_get_contents($interruptRoot . '/tests/mutant.pid');
    check($mutantPid > 0, 'The interrupted mutant test process exposes its PID.');
    check(!mutationProcessExists($mutantPid), 'Ctrl-C terminates the interrupted mutant test process.');
}

[$indexRoot, $indexSource] = mutationProject('kaly-mutation-index-', true);
$indexArguments = ['mutate', 'src/Price.php:7', 'tests/price.test.php'];
$editedSource = $indexSource . "// local edit\r\n";
putFile($indexRoot, 'src/Price.php', $editedSource);
$unstaged = mutationCli($indexRoot, $indexArguments);
checkSame(2, $unstaged['exit'], 'A source with unstaged changes is refused.');
checkContains('recoverable byte for byte', $unstaged['stderr'], 'The unstaged source refusal is explicit.');
checkSame($editedSource, file_get_contents($indexRoot . '/src/Price.php'), 'A refused proof keeps the local edit.');
mutationStage($indexRoot);
$staged = mutationCli($indexRoot, $indexArguments);
checkSame(0, $staged['exit'], 'A staged but uncommitted source can be proven while other files are untracked.');
checkSame($editedSource, file_get_contents($indexRoot . '/src/Price.php'), 'The staged local edit is restored byte for byte.');
mutationGit($indexRoot, ['update-index', '--assume-unchanged', 'src/Price.php']);
$hiddenEdit = $editedSource . "// hidden edit\n";
putFile($indexRoot, 'src/Price.php', $hiddenEdit);
$hiddenByFlag = mutationCli($indexRoot, $indexArguments);
checkSame(2, $hiddenByFlag['exit'], 'An assume-unchanged source cannot hide a local modification.');
checkContains('assume-unchanged/skip-worktree', $hiddenByFlag['stderr'], 'The hidden-index-flag refusal is explicit.');
checkSame($hiddenEdit, file_get_contents($indexRoot . '/src/Price.php'), 'A hidden local edit is never overwritten.');
putFile($indexRoot, 'src/Price.php', $editedSource);
checkSame(2, mutationCli($indexRoot, $indexArguments)['exit'], 'A byte-identical assume-unchanged source is still refused.');
mutationGit($indexRoot, ['update-index', '--no-assume-unchanged', 'src/Price.php']);
mutationGit($indexRoot, ['update-index', '--skip-worktree', 'src/Price.php']);
checkSame(2, mutationCli($indexRoot, $indexArguments)['exit'], 'A skip-worktree source is refused.');
mutationGit($indexRoot, ['update-index', '--no-skip-worktree', 'src/Price.php']);
mutationGit($indexRoot, ['rm', '--cached', '--quiet', 'src/Price.php']);
checkSame(2, mutationCli($indexRoot, $indexArguments)['exit'], 'An untracked source is refused.');
removeTree($indexRoot . '/.git');
$withoutRepository = mutationCli($indexRoot, $indexArguments);
checkSame(2, $withoutRepository['exit'], 'A workspace without Git is refused.');
checkContains('requires a Git repository', $withoutRepository['stderr'], 'The missing repository is explicit.');

[$alternateRoot, $alternateOriginal] = mutationProject('kaly-mutation-alternate-index-', true);
$alternateSource = $alternateOriginal . "// alternate index\n";
putFile($alternateRoot, 'src/Price.php', $alternateSource);
$alternateIndex = $alternateRoot . '/.git/alternate-index';
check(copy($alternateRoot . '/.git/index', $alternateIndex), 'The alternate Git index fixture can be created.');
$alternateEnvironment = ['GIT_INDEX_FILE' => $alternateIndex];
mutationGit($alternateRoot, ['add', 'src/Price.php'], $alternateEnvironment);
$alternateProof = mutationCli($alternateRoot, $indexArguments, $alternateEnvironment);
checkSame(0, $alternateProof['exit'], 'Recovery validation uses the alternate index selected by GIT_INDEX_FILE.');
checkSame($alternateSource, file_get_contents($alternateRoot . '/src/Price.php'), 'An alternate-index proof restores the staged source byte for byte.');
putFile($alternateRoot, 'src/Price.php', $alternateOriginal);
$mismatchedAlternate = mutationCli($alternateRoot, $indexArguments, $alternateEnvironment);
checkSame(2, $mismatchedAlternate['exit'], 'The default index cannot validate bytes missing from the alternate index.');
checkSame($alternateOriginal, file_get_contents($alternateRoot . '/src/Price.php'), 'A mismatched alternate-index refusal keeps the source untouched.');

[$eolRoot, $eolSource] = mutationProject('kaly-mutation-eol-', true);
putFile($eolRoot, '.gitattributes', "*.php text\n");
// Keep the checkout conversion deterministic instead of inheriting the host's
// native line ending. LF conversion cannot restore this CRLF fixture exactly.
mutationGit($eolRoot, ['config', 'core.eol', 'lf']);
mutationGit($eolRoot, ['add', '--renormalize', 'src/Price.php']);
$normalizedEol = mutationCli($eolRoot, $indexArguments);
checkSame(2, $normalizedEol['exit'], 'A source whose line endings differ from its indexed blob is refused.');
checkContains('recoverable byte for byte', $normalizedEol['stderr'], 'The byte-exact recovery refusal is explicit.');
checkSame($eolSource, file_get_contents($eolRoot . '/src/Price.php'), 'Line-ending normalization never rewrites the worktree source.');
mutationGit($eolRoot, ['config', 'core.eol', 'crlf']);
$recoverableEol = mutationCli($eolRoot, $indexArguments);
checkSame(0, $recoverableEol['exit'], 'Line endings restored by the active Git conversion remain provable.');
checkSame($eolSource, file_get_contents($eolRoot . '/src/Price.php'), 'A converted CRLF source is restored byte for byte.');

[$conflictRoot, $conflictSource] = mutationProject('kaly-mutation-conflict-', true);
putFile($conflictRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('edits the source while it is mutated', function (): void {
            $source = dirname(__DIR__) . '/src/Price.php';

            if (!str_contains((string) file_get_contents($source), '>= 100')) {
                file_put_contents($source, '// concurrent', FILE_APPEND);
            }

            expect(isPremium(100))->toBeTrue();
        }),
    ];
    PHP);
$conflict = mutationCli($conflictRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);
$conflictContents = (string) file_get_contents($conflictRoot . '/src/Price.php');
checkSame(1, $conflict['exit'], 'A concurrent source modification invalidates the proof.');
checkContains('changed concurrently', $conflict['stderr'], 'Concurrent modification is explicit.');
check(str_ends_with($conflictContents, '// concurrent'), 'Concurrently modified source is never overwritten silently.');
check(!str_contains($conflictContents, '>= 100'), 'The conflicting file is left exactly as found, for review with Git.');
checkSame(1, substr_count($conflict['stdout'], 'INVALID · Line 7'), 'An unrestored source stops the remaining mutations.');

[$technicalRoot] = mutationProject('kaly-mutation-technical-', false);
putFile($technicalRoot, 'src/Price.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    function classify(int $amount): bool
    {
        if ($amount >= 100) {
            throw new RuntimeException('technical failure');
        }

        return true;
    }
    PHP);
putFile($technicalRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('guard', function (): void {
            expect(classify(99))->toBeTrue();
        }),
    ];
    PHP);
mutationStage($technicalRoot);
$technical = mutationCli($technicalRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(1, $technical['exit'], 'A technical mutation failure invalidates the proof instead of counting as detection.');
checkContains('INVALID · Line 7: >= → <', $technical['stdout'], 'The technical mutant is reported invalid.');
check(!str_contains($technical['stdout'], 'DETECTED · Line 7: >= → <'), 'A runtime error is not positive proof evidence.');

[$utf8BoundaryRoot] = mutationProject('kaly-mutation-utf8-boundary-', false);
// Put the first two-byte character across the detail's 800-byte cut.
$utf8OutputPrefixBytes = strlen('ERROR tests/price.test.php::guard: RuntimeException: ');
$utf8Padding = str_repeat('A', 799 - $utf8OutputPrefixBytes);
$utf8Tail = str_repeat('é', 8);
putFile($utf8BoundaryRoot, 'src/Price.php', <<<PHP
    <?php

    declare(strict_types=1);

    function classify(int \$amount): bool
    {
        if (\$amount >= 100) {
            throw new RuntimeException('{$utf8Padding}{$utf8Tail}');
        }

        return true;
    }
    PHP);
putFile($utf8BoundaryRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('guard', function (): void {
            expect(classify(99))->toBeTrue();
        }),
    ];
    PHP);
mutationStage($utf8BoundaryRoot);
$utf8Boundary = mutationCli($utf8BoundaryRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--json=proof.json',
]);

checkSame(1, $utf8Boundary['exit'], 'A truncated UTF-8 mutation detail does not become a proof infrastructure error.');
check(is_file($utf8BoundaryRoot . '/proof.json'), 'A truncated UTF-8 mutation detail still produces the JSON report.');
$utf8Document = readJson($utf8BoundaryRoot . '/proof.json');
$invalidUtf8Details = 0;

foreach ($utf8Document['mutations'] ?? [] as $mutation) {
    $detail = $mutation['detail'] ?? null;

    if (!is_string($detail)) {
        continue;
    }

    $invalidUtf8Details++;
    checkSame(1, preg_match('//u', $detail), 'A truncated mutation detail remains valid UTF-8.');
    checkContains('…', $detail, 'The UTF-8 mutation detail exercises output truncation.');
    checkContains('ERROR tests/price.test.php::guard: RuntimeException: ', $detail, 'The mutation detail starts with the failing case.');
}

checkSame(2, $invalidUtf8Details, 'The UTF-8 truncation fixture reaches both invalid technical mutations.');

// A stub runner isolates the report shape: only the missing identity explains
// this failure, and the text output is too long to still show it.
[$missingRoot] = mutationProject('kaly-mutation-missing-', false);
putFile($missingRoot, 'runner.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    foreach ($argv as $argument) {
        if (str_starts_with($argument, '--json=')) {
            file_put_contents(substr($argument, 7), json_encode([
                'planningErrors' => [],
                'runtimeErrors' => [],
                'missing' => ['tests/price.test.php::lost', 'tests/price.test.php::other'],
                'tests' => [['id' => 'tests/price.test.php::boundary', 'status' => 'passed']],
            ]));
        }
    }

    echo str_repeat("PASSED padding\n", 200);
    exit(1);
    PHP);
$missingProof = (new \Kaly\Tests\Proof\ProofRunner(
    $missingRoot,
    $missingRoot . '/runner.php',
    [],
    new \Kaly\Tests\Proof\SourceTransaction($missingRoot, $missingRoot . '/src/Price.php'),
))->run((new \Kaly\Tests\Proof\ChallengeGenerator())->generate($missingRoot . '/src/Price.php', 7, 7));
checkContains('(missing)', (string) $missingProof->baseline->structuralError, 'A missing case invalidates the proof baseline.');
checkSame(
    'MISSING tests/price.test.php::lost: planned case produced no result',
    $missingProof->baseline->detail,
    'The proof detail names the missing case instead of the beginning of the runner output.',
);

[$skipDriftRoot] = mutationProject('kaly-mutation-skip-drift-', false);
putFile($skipDriftRoot, 'src/Price.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    function supported(): bool
    {
        return 1 >= 1;
    }
    PHP);
putFile($skipDriftRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\skip;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('conditional', function (): void {
            if (!supported()) {
                skip('unsupported');
            }

            expect(true)->toBeTrue();
        }),
        test('stable control', function (): void {
            expect(true)->toBeTrue();
        }),
    ];
    PHP);
mutationStage($skipDriftRoot);
$skipDrift = mutationCli($skipDriftRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(1, $skipDrift['exit'], 'An unexpected skip under mutation invalidates GREEN/RED comparison.');
checkContains('non-behavioral status skipped', $skipDrift['stdout'], 'The skipped mutant is not treated as detection.');

[$timeoutRoot] = mutationProject('kaly-mutation-timeout-', false);
putFile($timeoutRoot, 'src/Price.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    function burn(): bool
    {
        $i = 0;
        $spawned = false; $startedAt = microtime(true);
        while ($i < 10) {
            $i++;
            if (!$spawned && $i < -2) {
                $spawned = true;
                proc_open([PHP_BINARY, dirname(__DIR__) . '/tests/child.php'], [], $pipes);
            }
            if (microtime(true) - $startedAt > 5.0) {
                break;
            }
        }

        return true;
    }
    PHP);
putFile($timeoutRoot, 'tests/child.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    file_put_contents(__DIR__ . '/child.pid', (string) getmypid());
    sleep(30);
    PHP);
putFile($timeoutRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;
    use function Kaly\Tests\test;

    require_once dirname(__DIR__) . '/src/Price.php';

    return [
        test('loop', function (): void {
            expect(burn())->toBeTrue();
        }),
    ];
    PHP);
mutationStage($timeoutRoot);
$timeout = mutationCli($timeoutRoot, [
    'mutate', 'src/Price.php:10',
    'tests/price.test.php',
    '--mutation-timeout=1',
]);

checkSame(1, $timeout['exit'], 'A hanging mutant is bounded and invalid.');
checkContains('INVALID · Line 10: ++ → --', $timeout['stdout'], 'The timeout mutant is invalid rather than detected.');
checkContains('The test run exceeded the mutation process timeout', $timeout['stdout'], 'The bounded execution failure remains non-behavioral evidence.');
check(is_file($timeoutRoot . '/tests/child.pid'), 'The mutation-only child process starts before the timeout.');
$childPid = (int) file_get_contents($timeoutRoot . '/tests/child.pid');
$childAlive = $childPid > 0 && mutationProcessExists($childPid);

if ($childAlive) {
    mutationStopProcess($childPid);
}

checkSame(false, $childAlive, 'A mutation timeout terminates processes started by the timed-out runner.');

if (PHP_OS_FAMILY !== 'Windows') {
    $psPath = null;

    foreach (['/usr/bin/ps', '/bin/ps'] as $candidate) {
        if (!is_file($candidate)) {
            continue;
        }

        $psPath = $candidate;
        break;
    }

    check($psPath !== null, 'The POSIX process listing utility is available.');
    check(mkdir($timeoutRoot . '/tools'), 'The isolated utility directory can be created.');
    check(symlink($psPath, $timeoutRoot . '/tools/ps'), 'The process listing utility can be isolated.');
    $gitPath = trim(runProcess(['sh', '-c', 'command -v git'], $timeoutRoot)['stdout']);
    check($gitPath !== '' && symlink($gitPath, $timeoutRoot . '/tools/git'), 'Git stays available without the kill utility.');

    $previousPath = getenv('PATH');
    putenv('PATH=' . $timeoutRoot . '/tools');
    $fallbackStartedAt = microtime(true);

    try {
        $withoutKill = mutationCli($timeoutRoot, [
            'mutate', 'src/Price.php:10',
            'tests/price.test.php',
            '--mutation-timeout=1',
        ]);
    } finally {
        putenv($previousPath === false ? 'PATH' : 'PATH=' . $previousPath);
    }

    $fallbackElapsed = microtime(true) - $fallbackStartedAt;
    checkSame(1, $withoutKill['exit'], 'A missing kill utility does not change the invalid timeout verdict.');
    checkContains('The test run exceeded the mutation process timeout', $withoutKill['stdout'], 'The direct runner fallback preserves the timeout evidence.');
    check($fallbackElapsed < 4.0, 'The direct runner fallback keeps proc_close bounded when the kill utility is unavailable.');
}

[$targetSafetyRoot] = mutationProject('kaly-mutation-target-safety-', false);
$selfTarget = mutationCli($targetSafetyRoot, [
    'mutate', 'tests/price.test.php:12',
    'tests/price.test.php',
]);
$outsideTarget = mutationCli($targetSafetyRoot, [
    'mutate', '/etc/passwd:1',
    'tests/price.test.php',
]);
$untargeted = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
]);
$invalidCombination = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--filter=/boundary/',
]);
$combinedFilterScopes = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    '--filter=/boundary/',
    '--tests=tests',
]);
$nestedPlanCommand = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    'plan',
]);
$outerNestedPlan = mutationCli($targetSafetyRoot, [
    'plan', 'mutate', 'src/Price.php:7',
    'tests/price.test.php',
]);
$emptyTags = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--without=missing',
    '--requires=,',
]);

checkSame(2, $selfTarget['exit'], 'A test cannot mutate itself.');
checkSame(2, $outsideTarget['exit'], 'A target outside the workspace is rejected.');
checkSame(2, $untargeted['exit'], 'Mutation proof requires explicit test targeting.');
checkSame(2, $invalidCombination['exit'], 'Mutation proof rejects an invalid test selection combination before executing.');
checkContains(
    'A positional test target or --id cannot be combined with --filter.',
    $invalidCombination['stderr'],
    'Mutation proof explains the invalid test selection combination.',
);
checkSame(0, $combinedFilterScopes['exit'], 'Mutation proof composes a filtered scope with an explicit inventory.');
checkContains('Baseline · 1 tests · PASS', $combinedFilterScopes['stdout'], 'The filtered mutation inventory executes its matching baseline.');
checkSame(2, $nestedPlanCommand['exit'], 'Mutation proof rejects a nested plan command.');
checkContains('cannot be nested', $nestedPlanCommand['stderr'], 'The nested-command diagnostic is explicit.');
checkSame(2, $outerNestedPlan['exit'], 'Plan inspection rejects a nested mutation command.');
checkContains('cannot be nested', $outerNestedPlan['stderr'], 'The plan nested-command diagnostic is explicit.');
checkSame(0, $emptyTags['exit'], 'A targeted mutation proof composes with resource constraints.');
checkContains('Baseline · 1 tests · PASS', $emptyTags['stdout'], 'A targeted mutation proof with non-matching resource constraints executes normally.');

$mutationTargetBefore = file_get_contents($targetSafetyRoot . '/src/Price.php');
$mutationTestBefore = file_get_contents($targetSafetyRoot . '/tests/price.test.php');
$overwriteTarget = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--json=src/Price.php',
]);
$overwriteSelectedTest = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    'tests/price.test.php',
    '--json=tests/price.test.php',
]);
$overwriteIdentityTest = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    '--id=tests/price.test.php::boundary',
    '--json=tests/price.test.php',
]);
$overwriteFilteredTest = mutationCli($targetSafetyRoot, [
    'mutate', 'src/Price.php:7',
    '--filter=/boundary/',
    '--json=tests/price.test.php',
]);

[$classSelectionRoot] = mutationProject('kaly-mutation-class-report-', true);
putFile($classSelectionRoot, 'selection.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use Kaly\Tests\Selection\SelectionConfig;

    return SelectionConfig::create()->tests('spec');
    PHP);
putFile($classSelectionRoot, 'spec/ServiceTest.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use Kaly\Tests\TestCase;

    use function Kaly\Tests\expect;

    require_once dirname(__DIR__) . '/src/Price.php';

    final class ServiceTest extends TestCase
    {
        public function testOk(): void
        {
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
        }
    }
    PHP);
$classTestBefore = file_get_contents($classSelectionRoot . '/spec/ServiceTest.php');
$overwriteClassIdentityTest = mutationCli($classSelectionRoot, [
    'mutate', 'src/Price.php:7',
    '--id=ServiceTest::testOk',
    '--json=spec/ServiceTest.php',
]);

[$sharedCallbackRoot] = mutationProject('kaly-mutation-callback-report-', true);
putFile($sharedCallbackRoot, 'tests/shared-callback.inc', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\expect;

    require_once dirname(__DIR__) . '/src/Price.php';

    return static function (): void {
        expect(isPremium(100))->toBeTrue();
        expect(isPremium(99))->toBeFalse();
    };
    PHP);
putFile($sharedCallbackRoot, 'tests/price.test.php', <<<'PHP'
    <?php

    declare(strict_types=1);

    use function Kaly\Tests\test;

    return test('boundary', require __DIR__ . '/shared-callback.inc');
    PHP);
$sharedCallbackBefore = file_get_contents($sharedCallbackRoot . '/tests/shared-callback.inc');
$overwriteSharedCallback = mutationCli($sharedCallbackRoot, [
    'mutate', 'src/Price.php:7',
    '--id=tests/price.test.php::boundary',
    '--json=tests/shared-callback.inc',
]);

if (PHP_OS_FAMILY !== 'Windows') {
    [$symlinkProviderRoot] = mutationProject('kaly-mutation-provider-report-', true);
    putFile($symlinkProviderRoot, 'selection.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Kaly\Tests\Selection\SelectionConfig;

        return SelectionConfig::create()->tests('spec');
        PHP);
    putFile($symlinkProviderRoot, 'spec/helper.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use function Kaly\Tests\expect;
        use function Kaly\Tests\test;

        require_once dirname(__DIR__) . '/src/Price.php';

        return test('boundary', static function (): void {
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
        });
        PHP);
    putFile($symlinkProviderRoot, 'spec/provider.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        return require __DIR__ . '/helper.php';
        PHP);
    check(symlink('provider.php', $symlinkProviderRoot . '/spec/service.test.php'), 'The symlinked provider fixture is created.');
    $providerBefore = file_get_contents($symlinkProviderRoot . '/spec/provider.php');
    $overwriteSymlinkedProvider = mutationCli($symlinkProviderRoot, [
        'mutate', 'src/Price.php:7',
        '--id=spec/service.test.php::boundary',
        '--json=spec/provider.php',
    ]);

    checkSame(2, $overwriteSymlinkedProvider['exit'], 'The mutation report cannot overwrite a symlinked test provider.');
    checkContains('PHP file', $overwriteSymlinkedProvider['stderr'], 'The symlinked provider collision is explicit.');
    checkSame($providerBefore, file_get_contents($symlinkProviderRoot . '/spec/provider.php'), 'A rejected mutation report leaves the symlinked provider unchanged.');

    [$conventionAliasRoot] = mutationProject('kaly-mutation-alias-report-', true);
    putFile($conventionAliasRoot, 'selection.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Kaly\Tests\Selection\SelectionConfig;

        return SelectionConfig::create()->tests('spec');
        PHP);
    putFile($conventionAliasRoot, 'support/definitions.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use function Kaly\Tests\expect;
        use function Kaly\Tests\test;

        require_once dirname(__DIR__) . '/src/Price.php';

        return test('boundary', static function (): void {
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
        });
        PHP);
    putFile($conventionAliasRoot, 'support/loader.inc', <<<'PHP'
        <?php

        declare(strict_types=1);

        return require __DIR__ . '/definitions.php';
        PHP);
    check(mkdir($conventionAliasRoot . '/spec'), 'The custom inventory directory is created.');
    check(symlink('../support/loader.inc', $conventionAliasRoot . '/spec/alias.test.php'), 'The convention-named alias fixture is created.');
    $loaderBefore = file_get_contents($conventionAliasRoot . '/support/loader.inc');
    $overwriteConventionAlias = mutationCli($conventionAliasRoot, [
        'mutate', 'src/Price.php:7',
        '--filter=/boundary/',
        '--selection=selection.php',
        '--json=spec/alias.test.php',
    ]);

    checkSame(2, $overwriteConventionAlias['exit'], 'The mutation report cannot use a test-convention alias.');
    checkContains('test file', $overwriteConventionAlias['stderr'], 'The convention-named alias collision is explicit.');
    checkSame($loaderBefore, file_get_contents($conventionAliasRoot . '/support/loader.inc'), 'A rejected mutation report leaves the aliased loader unchanged.');

    [$danglingAliasRoot] = mutationProject('kaly-mutation-dangling-report-', true);
    putFile($danglingAliasRoot, 'selection.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Kaly\Tests\Selection\SelectionConfig;

        return SelectionConfig::create()->tests('spec');
        PHP);
    putFile($danglingAliasRoot, 'spec/service.test.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use function Kaly\Tests\expect;
        use function Kaly\Tests\test;

        require_once dirname(__DIR__) . '/src/Price.php';

        return test('boundary', static function (): void {
            expect(isPremium(100))->toBeTrue();
            expect(isPremium(99))->toBeFalse();
        });
        PHP);
    check(symlink('spec/generated.test.php', $danglingAliasRoot . '/report.json'), 'The dangling report alias fixture is created.');
    $overwriteDanglingAlias = mutationCli($danglingAliasRoot, [
        'mutate', 'src/Price.php:7',
        '--filter=/boundary/',
        '--selection=selection.php',
        '--json=report.json',
    ]);

    checkSame(2, $overwriteDanglingAlias['exit'], 'The mutation report cannot create a test file through a dangling alias.');
    checkContains('test file', $overwriteDanglingAlias['stderr'], 'The dangling alias collision is explicit.');
    check(!file_exists($danglingAliasRoot . '/spec/generated.test.php'), 'A rejected mutation report does not create the aliased test file.');
}

checkSame(2, $overwriteTarget['exit'], 'The mutation report cannot overwrite the mutation target.');
checkContains('mutation target', $overwriteTarget['stderr'], 'The mutation target report collision is explicit.');
checkSame(2, $overwriteSelectedTest['exit'], 'The mutation report cannot overwrite the selected test file.');
checkContains('selected test file', $overwriteSelectedTest['stderr'], 'The selected test report collision is explicit.');
checkSame(2, $overwriteIdentityTest['exit'], 'The mutation report cannot overwrite a test resolved through --id.');
checkContains('test input file', $overwriteIdentityTest['stderr'], 'The identity input collision is explicit.');
checkSame(2, $overwriteFilteredTest['exit'], 'The mutation report cannot overwrite a test resolved through --filter.');
checkContains('test input file', $overwriteFilteredTest['stderr'], 'The filtered input collision is explicit.');
checkSame(2, $overwriteClassIdentityTest['exit'], 'The mutation report cannot overwrite a class-based test resolved through --id.');
checkContains('test file', $overwriteClassIdentityTest['stderr'], 'The class identity report collision is explicit.');
checkSame($classTestBefore, file_get_contents($classSelectionRoot . '/spec/ServiceTest.php'), 'A rejected mutation report leaves the class-based test unchanged.');
checkSame(2, $overwriteSharedCallback['exit'], 'The mutation report cannot overwrite an executed shared callback file.');
checkContains('executed test source file', $overwriteSharedCallback['stderr'], 'The executed source collision is explicit.');
checkSame($sharedCallbackBefore, file_get_contents($sharedCallbackRoot . '/tests/shared-callback.inc'), 'A rejected mutation report leaves the shared callback unchanged.');
checkSame($mutationTargetBefore, file_get_contents($targetSafetyRoot . '/src/Price.php'), 'A rejected mutation report leaves the target unchanged.');
checkSame($mutationTestBefore, file_get_contents($targetSafetyRoot . '/tests/price.test.php'), 'A rejected mutation report leaves the selected test unchanged.');

completeContractHarness('mutation');
