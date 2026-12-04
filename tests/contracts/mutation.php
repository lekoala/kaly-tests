<?php

declare(strict_types=1);

/**
 * Independent CLI contract for experimental targeted mutation proofs.
 */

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

    return [$root, $source];
}

/** @param list<string> $args */
function mutationCli(string $root, array $args): array
{
    return runProcess(array_merge(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kaly-tests'],
        $args,
    ), $root);
}

[$strongRoot, $strongSource] = mutationProject('kaly-mutation-strong-', true);
$history = '{"tests":{"previous":{"status":"failed"}}}' . "\n";
putFile($strongRoot, '.kaly-tests/failed.json', $history);
$strong = mutationCli($strongRoot, [
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
    '--require-detected',
    '--json=proof.json',
]);

checkSame(0, $strong['exit'], 'Detected mutations still produce a successful proof command.');
checkContains('Baseline · 1 tests', $strong['stdout'], 'The baseline test count is reported.');
checkContains('3/3 mutations detected', $strong['stdout'], 'A strict boundary test detects every comparison mutation.');
checkContains('VERIFIED', $strong['stdout'], 'Source restoration is verified.');
checkContains('Detection requirement' . "\n" . 'SATISFIED', $strong['stdout'], 'A fully detected proof satisfies the strict regression mode.');
checkSame($strongSource, file_get_contents($strongRoot . '/src/Price.php'), 'Mutation restores the original source byte for byte.');
checkSame($history, file_get_contents($strongRoot . '/.kaly-tests/failed.json'), 'Mutation executions do not read or write failure history.');
$document = readJson($strongRoot . '/proof.json');
checkSame('mutation-proof', $document['kind'] ?? null, 'The JSON report uses the mutation-proof kind.');
checkSame(3, $document['summary']['detected'] ?? null, 'The JSON summary counts detected mutations.');
checkSame('verified', $document['restoration'] ?? null, 'The JSON report records verified restoration.');
checkSame(true, $document['successful'] ?? null, 'The JSON report records strict proof success.');

[$weakRoot] = mutationProject('kaly-mutation-weak-', false);
$weak = mutationCli($weakRoot, [
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(0, $weak['exit'], 'An undetected mutation is evidence, not a proof infrastructure failure.');
checkContains('UNDETECTED', $weak['stdout'], 'A weak boundary test exposes an undetected mutation.');
checkContains('2/3 mutations detected', $weak['stdout'], 'Detected and surviving mutations are counted without a score.');

$strictWeak = mutationCli($weakRoot, [
    '--mutate=src/Price.php:7',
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
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
    '--allow-risky',
]);

checkSame(1, $risky['exit'], 'A risky assertion-free test cannot produce a false proof.');
checkContains('risky cases without assertions', $risky['stdout'], 'The risky proof invalidation is explicit.');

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
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(1, $failing['exit'], 'A failing baseline invalidates the proof.');
checkContains('Baseline · 1 tests', $failing['stdout'], 'The invalid baseline is still reported.');
checkContains('Final baseline', $failing['stdout'], 'The report states that the final baseline was not reached.');
checkContains('NOT RUN', $failing['stdout'], 'Mutations are not evaluated after a failing baseline.');
checkSame($failingSource, file_get_contents($failingRoot . '/src/Price.php'), 'A failing baseline leaves the source untouched.');

[$recoveryRoot, $recoverySource] = mutationProject('kaly-mutation-recovery-', true);
$mutated = str_replace('>= 100', '> 100', $recoverySource);
$backup = $recoveryRoot . '/.kaly-tests/proof/original.bin';
putFile($recoveryRoot, '.kaly-tests/proof/original.bin', $recoverySource);
putFile($recoveryRoot, '.kaly-tests/proof/transaction.json', json_encode([
    'file' => $recoveryRoot . '/src/Price.php',
    'backup' => $backup,
    'originalHash' => hash('sha256', $recoverySource),
    'mutatedHash' => hash('sha256', $mutated),
], JSON_THROW_ON_ERROR));
putFile($recoveryRoot, 'src/Price.php', $mutated);
$recovery = mutationCli($recoveryRoot, [
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(0, $recovery['exit'], 'An interrupted mutation transaction is recovered before proving.');
checkSame($recoverySource, file_get_contents($recoveryRoot . '/src/Price.php'), 'Interrupted recovery restores the original source byte for byte.');
check(!is_file($recoveryRoot . '/.kaly-tests/proof/transaction.json'), 'Recovered transaction state is removed.');

[$conflictRoot, $conflictSource] = mutationProject('kaly-mutation-conflict-', true);
$conflictMutation = str_replace('>= 100', '> 100', $conflictSource);
$concurrent = $conflictMutation . "// concurrent\n";
$conflictBackup = $conflictRoot . '/.kaly-tests/proof/original.bin';
putFile($conflictRoot, '.kaly-tests/proof/original.bin', $conflictSource);
putFile($conflictRoot, '.kaly-tests/proof/transaction.json', json_encode([
    'file' => $conflictRoot . '/src/Price.php',
    'backup' => $conflictBackup,
    'originalHash' => hash('sha256', $conflictSource),
    'mutatedHash' => hash('sha256', $conflictMutation),
], JSON_THROW_ON_ERROR));
putFile($conflictRoot, 'src/Price.php', $concurrent);
$conflict = mutationCli($conflictRoot, [
    '--mutate=src/Price.php:7',
    'tests/price.test.php',
]);

checkSame(2, $conflict['exit'], 'A concurrent source modification stops the proof command.');
checkContains('changed concurrently', $conflict['stderr'], 'Concurrent modification is explicit.');
checkSame($concurrent, file_get_contents($conflictRoot . '/src/Price.php'), 'Concurrently modified source is never overwritten silently.');
checkSame($conflictSource, file_get_contents($conflictBackup), 'The byte-exact backup remains available after a conflict.');

printf("Mutation contract harness passed (%d checks).\n", ContractHarnessState::$checks);
exit(0);
