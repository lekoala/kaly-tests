<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use InvalidArgumentException;
use Kaly\Tests\Reporting\OutputPathGuard;
use Throwable;

use function array_map;
use function dirname;
use function explode;
use function fwrite;
use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function preg_replace;
use function realpath;
use function str_replace;
use function str_starts_with;
use function strrpos;
use function strtoupper;
use function str_ends_with;
use function strlen;
use function substr;
use function strtok;
use function trim;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const STDERR;
use const STDOUT;

/**
 * CLI adapter for targeted lexical mutation challenges.
 *
 * @internal Implementation detail, not part of the public engine surface.
 */
final class MutationCommand
{
    private readonly OutputPathGuard $outputPathGuard;

    public function __construct(
        private readonly string $root,
        private readonly string $binaryPath,
    ) {
        $this->outputPathGuard = new OutputPathGuard($root);
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            [$target, $runnerArgs, $jsonPath, $help, $requireDetected, $timeoutSeconds] = $this->parse($argv);

            if ($help) {
                fwrite(STDOUT, $this->usage());

                return 0;
            }

            if (!$this->hasExplicitTestTargeting($runnerArgs)) {
                throw new InvalidArgumentException('Mutation proof requires explicit test targeting: a test file, --id, --filter or --tests.');
            }

            [$file, $startLine, $endLine] = $this->parseTarget($target);
            $this->assertSafeMutationTarget($file, $runnerArgs);

            if ($jsonPath !== null) {
                $this->assertSafeReportPath($jsonPath, $file, $runnerArgs);
            }

            $transaction = new SourceTransaction($this->root);
            $transaction->acquire();
            $challenges = (new ChallengeGenerator())->generate($file, $startLine, $endLine);

            if ($challenges === []) {
                throw new InvalidArgumentException('No supported mutation operators were found in the targeted line range.');
            }

            fwrite(STDOUT, 'Kaly Tests — Mutation proof' . "\n\n");
            fwrite(STDOUT, 'Target · ' . ProofResult::relativeFile($file, $this->root) . ':' . $startLine
                . ($endLine === $startLine ? '' : '-' . $endLine) . "\n\n");

            $progress = function (string $stage, object $payload): void {
                fwrite(STDOUT, $this->renderProgress($stage, $payload));
            };
            $report = (new ProofRunner($this->root, $this->binaryPath, $runnerArgs, $transaction, $timeoutSeconds))
                ->run($challenges, $progress);
            fwrite(STDOUT, $this->render($report, $file, $startLine, $endLine, $requireDetected));

            if ($jsonPath !== null) {
                $executedInputs = [];

                foreach ($report->baseline->caseStatuses as $id => $_status) {
                    $testFile = explode('::', $id, 2)[0];

                    if (str_ends_with($testFile, '.test.php')) {
                        $executedInputs['the executed test file ' . $testFile] = $this->absolute($testFile);
                    }
                }

                $this->assertSafeReportPath($jsonPath, $file, $runnerArgs, $executedInputs);
                $this->writeJson($jsonPath, $this->document($report, $file, $startLine, $endLine, $requireDetected));
            }

            return $this->proofSuccessful($report, $requireDetected) ? 0 : 1;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'kaly-tests: ' . $exception->getMessage() . "\n");

            return 2;
        }
    }

    /**
     * @param list<string> $argv
     * @return array{string, list<string>, ?string, bool, bool, int}
     */
    private function parse(array $argv): array
    {
        $target = null;
        $jsonPath = null;
        $help = false;
        $requireDetected = false;
        $timeoutSeconds = 30;
        $runnerArgs = [];

        foreach ($argv as $argument) {
            if (str_starts_with($argument, '--mutate=')) {
                if ($target !== null) {
                    throw new InvalidArgumentException('Only one --mutate target is supported.');
                }

                $target = substr($argument, 9);

                if (trim($target) === '') {
                    throw new InvalidArgumentException('--mutate requires FILE:LINE or FILE:START-END.');
                }

                continue;
            }

            if ($argument === '--mutate') {
                throw new InvalidArgumentException('--mutate requires FILE:LINE or FILE:START-END.');
            }

            if ($argument === '--require-detected') {
                $requireDetected = true;
                continue;
            }

            if ($argument === '--help' || $argument === '-h') {
                $help = true;
                continue;
            }

            if (str_starts_with($argument, '--mutation-timeout=')) {
                $timeoutSeconds = (int) substr($argument, 19);

                if ($timeoutSeconds < 1) {
                    throw new InvalidArgumentException('--mutation-timeout requires a positive number of seconds.');
                }

                continue;
            }

            if (str_starts_with($argument, '--json=')) {
                $jsonPath = substr($argument, 7);

                if (trim($jsonPath) === '') {
                    throw new InvalidArgumentException('--json requires a mutation report path.');
                }

                continue;
            }

            $this->assertAllowedRunnerArgument($argument);
            $runnerArgs[] = $argument;
        }

        if ($help) {
            return ['', [], null, true, false, 30];
        }

        if ($target === null) {
            throw new InvalidArgumentException('Missing required --mutate=FILE:LINE target.');
        }

        $this->assertRunnerArgumentCombinations($runnerArgs);

        return [$target, $runnerArgs, $jsonPath, false, $requireDetected, $timeoutSeconds];
    }

    /** @param list<string> $runnerArgs */
    private function assertRunnerArgumentCombinations(array $runnerArgs): void
    {
        $positional = false;
        $id = false;
        $tests = false;
        $filter = false;
        $tagRestricted = false;

        foreach ($runnerArgs as $argument) {
            if (!str_starts_with($argument, '-')) {
                $positional = true;
                continue;
            }

            $id = $id || str_starts_with($argument, '--id=');
            $tests = $tests || str_starts_with($argument, '--tests=');
            $filter = $filter || str_starts_with($argument, '--filter=');
            $tagRestricted = $tagRestricted
                || $this->hasTagValues($argument, '--without=')
                || $this->hasTagValues($argument, '--requires=');
        }

        if ($positional && $id) {
            throw new InvalidArgumentException('A positional test target cannot be combined with --id.');
        }

        $targeted = $positional || $id;
        if ($targeted && $tests) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --tests.');
        }
        if ($targeted && $filter) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --filter.');
        }
        if ($targeted && $tagRestricted) {
            throw new InvalidArgumentException('A positional test target or --id cannot be combined with --without or --requires.');
        }
    }

    private function hasTagValues(string $argument, string $prefix): bool
    {
        if (!str_starts_with($argument, $prefix)) {
            return false;
        }

        foreach (explode(',', substr($argument, strlen($prefix))) as $tag) {
            if (trim($tag) !== '') {
                return true;
            }
        }

        return false;
    }

    private function assertAllowedRunnerArgument(string $argument): void
    {
        $disabledPrefixes = [
            '--json',
            '--junit',
            '--events',
            '--failed-history',
            '--incremental',
        ];

        foreach ($disabledPrefixes as $prefix) {
            if ($argument === $prefix || str_starts_with($argument, $prefix . '=')) {
                throw new InvalidArgumentException($prefix . ' is not available in mutation mode.');
            }
        }

        foreach (['--plan', '--changed', '--catalog-check', '--require-complete'] as $flag) {
            if ($argument === $flag || str_starts_with($argument, $flag . '=')) {
                throw new InvalidArgumentException($flag . ' is not available in mutation mode.');
            }
        }

        if (str_starts_with($argument, '--worker=')) {
            throw new InvalidArgumentException('The internal worker mode cannot be used in mutation mode.');
        }
    }

    /** @return array{string, int, int} */
    private function parseTarget(string $target): array
    {
        $separator = strrpos($target, ':');

        if ($separator === false) {
            throw new InvalidArgumentException('--mutate requires FILE:LINE or FILE:START-END.');
        }

        $file = substr($target, 0, $separator);
        $range = substr($target, $separator + 1);
        $matches = [];

        if ($file === '' || preg_match('/^(\d+)(?:-(\d+))?$/', $range, $matches) !== 1) {
            throw new InvalidArgumentException('--mutate requires FILE:LINE or FILE:START-END.');
        }

        $start = (int) $matches[1];
        $end = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : $start;

        if ($start < 1 || $end < $start) {
            throw new InvalidArgumentException('Invalid --mutate line range: ' . $range);
        }

        return [$this->absolute($file), $start, $end];
    }

    private function render(ProofReport $report, string $file, int $startLine, int $endLine, bool $requireDetected): string
    {
        $detected = $report->countWithStatus(ProofResult::DETECTED);
        $invalid = $report->countWithStatus(ProofResult::INVALID);
        $lines = [
            '',
            'Proof summary',
            'Target · ' . ProofResult::relativeFile($file, $this->root) . ':' . $startLine
                . ($endLine === $startLine ? '' : '-' . $endLine),
            'Source restoration',
            $report->restorationVerified ? 'VERIFIED' : 'FAILED',
            '',
            'Final baseline',
            $report->finalBaseline === null ? 'NOT RUN' : ($report->finalBaseline->passed ? 'PASS' : 'INVALID'),
            '',
            $detected . '/' . $report->total() . ' mutations detected'
                . ($invalid === 0 ? '' : ' · ' . $invalid . ' invalid'),
        ];

        if ($requireDetected) {
            $lines[] = 'Detection requirement';
            $lines[] = $report->countWithStatus(ProofResult::UNDETECTED) === 0 ? 'SATISFIED' : 'FAILED';
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    private function renderProgress(string $stage, object $payload): string
    {
        if ($payload instanceof ProofEvidence) {
            $label = $stage === 'baseline' ? 'Baseline' : 'Final baseline';

            $line = $label . ' · ' . $payload->testCount . ' tests · '
                . ($payload->passed ? 'PASS' : 'INVALID')
                . ($payload->structuralError === null ? '' : ' · ' . $payload->structuralError);

            if (!$payload->passed && $payload->structuralError === null && $payload->detail !== null) {
                $detail = strtok($payload->detail, "\n");

                if (is_string($detail) && $detail !== '') {
                    $line .= ' · ' . $detail;
                }
            }

            return $line . "\n";
        }

        if ($payload instanceof ProofResult) {
            $line = strtoupper($payload->status) . ' · ' . $payload->challenge->label();

            if ($payload->witnessId !== null) {
                $line .= ' · witness ' . $payload->witnessId;
            } elseif ($payload->detail !== null) {
                $detail = strtok($payload->detail, "\n");

                if (is_string($detail) && $detail !== '') {
                    $line .= ' · ' . $detail;
                }
            }

            return $line . "\n";
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function document(ProofReport $report, string $file, int $startLine, int $endLine, bool $requireDetected): array
    {
        return [
            'schemaVersion' => 1,
            'kind' => 'mutation-proof',
            'target' => [
                'file' => ProofResult::relativeFile($file, $this->root),
                'startLine' => $startLine,
                'endLine' => $endLine,
            ],
            'baseline' => $report->baseline->document(),
            'finalBaseline' => $report->finalBaseline?->document(),
            'restoration' => $report->restorationVerified ? 'verified' : 'failed',
            'mechanicsValid' => $report->mechanicsValid,
            'requireDetected' => $requireDetected,
            'successful' => $this->proofSuccessful($report, $requireDetected),
            'summary' => [
                'total' => $report->total(),
                'detected' => $report->countWithStatus(ProofResult::DETECTED),
                'undetected' => $report->countWithStatus(ProofResult::UNDETECTED),
                'invalid' => $report->countWithStatus(ProofResult::INVALID),
            ],
            'mutations' => array_map(
                fn (ProofResult $result): array => $result->document($this->root),
                $report->results,
            ),
        ];
    }

    /** @param list<string> $runnerArgs */
    private function hasExplicitTestTargeting(array $runnerArgs): bool
    {
        foreach ($runnerArgs as $argument) {
            if ($argument !== '' && !str_starts_with($argument, '-')) {
                return true;
            }

            foreach (['--id=', '--filter=', '--tests='] as $prefix) {
                if (str_starts_with($argument, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $runnerArgs */
    private function assertSafeMutationTarget(string $file, array $runnerArgs): void
    {
        $root = realpath($this->root);
        $target = realpath($file);

        if ($root === false || $target === false || !$this->withinPath($target, $root)) {
            throw new InvalidArgumentException('Mutation targets must be existing files inside the workspace.');
        }

        $proofState = $root . '/.kaly-tests/proof';

        if ($this->withinPath($target, $proofState)) {
            throw new InvalidArgumentException('Mutation proof state files cannot be mutation targets.');
        }

        $engineSource = realpath(dirname(__DIR__));

        if ($engineSource !== false && $this->withinPath($target, $engineSource)) {
            throw new InvalidArgumentException('The kaly-tests runner cannot mutate itself.');
        }

        if (str_ends_with($target, '.test.php')) {
            throw new InvalidArgumentException('A test definition cannot be its own mutation target.');
        }

        foreach ($runnerArgs as $argument) {
            if ($argument === '' || str_starts_with($argument, '-')) {
                continue;
            }

            $selected = preg_replace('/:\\d+$/', '', $argument) ?? $argument;
            $selectedPath = realpath($this->absolute($selected));

            if ($selectedPath !== false && $selectedPath === $target) {
                throw new InvalidArgumentException('The selected test file cannot be its own mutation target.');
            }
        }
    }

    /**
     * @param list<string> $runnerArgs
     * @param array<string, string> $additionalInputs Input label => path
     */
    private function assertSafeReportPath(string $path, string $target, array $runnerArgs, array $additionalInputs = []): void
    {
        $proofState = $this->root . '/.kaly-tests/proof';
        $protectedInputs = [
            'the mutation target' => $target,
            'tests/config.php' => $this->absolute('tests/config.php'),
            'proof recovery state' => $proofState . '/transaction.json',
            'the proof backup' => $proofState . '/original.bin',
            'the proof lock' => $proofState . '/proof.lock',
        ] + $additionalInputs;
        $inventoryPaths = [];

        foreach ($runnerArgs as $argument) {
            if ($argument !== '' && !str_starts_with($argument, '-')) {
                $selected = preg_replace('/:\d+$/', '', $argument) ?? $argument;
                $protectedInputs['the selected test file'] = $this->absolute($selected);

                continue;
            }

            foreach ([
                '--resources=' => 'the resource definitions',
                '--selection=' => 'the selection configuration',
                '--bootstrap=' => 'the project bootstrap',
                '--catalog=' => 'the active catalog',
            ] as $prefix => $label) {
                if (str_starts_with($argument, $prefix)) {
                    $protectedInputs[$label] = $this->absolute(substr($argument, strlen($prefix)));
                }
            }

            if (str_starts_with($argument, '--tests=')) {
                $inventoryPaths[] = substr($argument, strlen('--tests='));
            }
        }

        // Exact identities and filters do not name their files lexically. Scan
        // the explicit or conventional inventory without loading user code; the
        // post-run validation below additionally uses the executed identities,
        // which covers custom selection inventories before the report is opened.
        foreach ($this->outputPathGuard->testInputFiles($inventoryPaths === [] ? ['tests'] : $inventoryPaths) as $testInputFile) {
            $protectedInputs['the test input file ' . $testInputFile] = $testInputFile;
        }

        $this->outputPathGuard->validate($path, '--json', $protectedInputs);
    }

    private function withinPath(string $path, string $directory): bool
    {
        $path = str_replace('\\', '/', $path);
        $directory = str_replace('\\', '/', $directory);

        return $path === $directory || str_starts_with($path, rtrim($directory, '/') . '/');
    }

    private function proofSuccessful(ProofReport $report, bool $requireDetected): bool
    {
        if (!$report->mechanicsValid) {
            return false;
        }

        return !$requireDetected || $report->countWithStatus(ProofResult::UNDETECTED) === 0;
    }

    /** @param array<string, mixed> $document */
    private function writeJson(string $path, array $document): void
    {
        $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";

        $this->outputPathGuard->writeAtomic($path, $json, 'mutation JSON report');
    }

    private function absolute(string $path): string
    {
        if ($this->isAbsolutePath($path)) {
            return $path;
        }

        return $this->root . '/' . $path;
    }

    private function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/')) {
            return true;
        }

        return strlen($path) >= 3
            && (($path[0] >= 'A' && $path[0] <= 'Z') || ($path[0] >= 'a' && $path[0] <= 'z'))
            && $path[1] === ':'
            && in_array($path[2], ['/', '\\'], true);
    }

    private function usage(): string
    {
        return <<<'TEXT'
Usage: kaly-tests --mutate=FILE:LINE|--mutate=FILE:START-END [test selection options]

  --mutate=FILE:LINE    Generate independent lexical mutations for one line
  --mutate=FILE:START-END
                        Generate independent lexical mutations for a line range
  --json=FILE           Write a machine-readable mutation proof report
  --require-detected    Fail the command when any generated mutation survives
  --mutation-timeout=SEC
                        Bound every isolated execution (default: 30 seconds)
  --help                Show this help

Ordinary test selection options such as --id, --filter, --tests, --resources,
--selection and a positional test file target are forwarded to each isolated
test execution. Failure history, evidence reuse, ordinary run reports and
worker internals are disabled or rejected so mutation runs cannot contaminate
ordinary runs.

TEXT;
    }
}
