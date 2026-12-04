<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_map;
use function dirname;
use function file_put_contents;
use function fwrite;
use function implode;
use function is_dir;
use function is_string;
use function json_encode;
use function mkdir;
use function preg_match;
use function str_starts_with;
use function strrpos;
use function strtoupper;
use function substr;
use function trim;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const STDERR;
use const STDOUT;

/**
 * CLI adapter for targeted lexical mutation challenges.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class MutationCommand
{
    /**
     */
    public function __construct(
        private readonly string $root,
        private readonly string $binaryPath,
    ) {}

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        try {
            [$target, $runnerArgs, $jsonPath, $help, $requireDetected] = $this->parse($argv);

            if ($help) {
                fwrite(STDOUT, $this->usage());

                return 0;
            }

            [$file, $startLine, $endLine] = $this->parseTarget($target);
            $transaction = new SourceTransaction($this->root);
            $transaction->acquire();
            $challenges = (new ChallengeGenerator())->generate($file, $startLine, $endLine);

            if ($challenges === []) {
                throw new InvalidArgumentException('No supported mutation operators were found in the targeted line range.');
            }

            $report = (new ProofRunner($this->root, $this->binaryPath, $runnerArgs, $transaction))->run($challenges);
            fwrite(STDOUT, $this->render($report, $file, $startLine, $endLine, $requireDetected));

            if ($jsonPath !== null) {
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
     * @return array{string, list<string>, ?string, bool, bool}
     */
    private function parse(array $argv): array
    {
        $target = null;
        $jsonPath = null;
        $help = false;
        $requireDetected = false;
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
            return ['', [], null, true, false];
        }

        if ($target === null) {
            throw new InvalidArgumentException('Missing required --mutate=FILE:LINE target.');
        }

        return [$target, $runnerArgs, $jsonPath, false, $requireDetected];
    }

    private function assertAllowedRunnerArgument(string $argument): void
    {
        $disabledPrefixes = [
            '--json',
            '--junit',
            '--events',
            '--write-evidence',
            '--evidence-producer',
            '--trust-producer',
            '--reuse-from',
            '--failed-history',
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
        /** @var list<string> $lines */
        $lines = [];
        $lines[] = 'Kaly Tests — Mutation proof';
        $lines[] = '';
        $lines[] = 'Target · ' . ProofResult::relativeFile($file, $this->root) . ':' . $startLine
            . ($endLine === $startLine ? '' : '-' . $endLine);
        $lines[] = '';
        $lines[] = 'Baseline · ' . $report->baseline->testCount . ' tests';
        $lines[] = $report->baseline->passed ? 'PASS' : 'INVALID';
        $this->appendDetail($lines, $report->baseline);

        foreach ($report->results as $result) {
            $lines[] = '';
            $lines[] = $result->challenge->label();
            $lines[] = strtoupper($result->status);

            if ($result->witnessId !== null) {
                $witness = 'Witness: ' . $result->witnessId;

                if (is_string($result->witnessMessage) && trim($result->witnessMessage) !== '') {
                    $witness .= ' · ' . trim($result->witnessMessage);
                }

                $lines[] = $witness;
            }

            if ($result->detail !== null) {
                $lines[] = 'Detail: ' . $result->detail;
            }
        }

        $lines[] = '';
        $lines[] = 'Source restoration';
        $lines[] = $report->restorationVerified ? 'VERIFIED' : 'FAILED';
        $lines[] = '';
        $lines[] = 'Final baseline';

        if ($report->finalBaseline === null) {
            $lines[] = 'NOT RUN';
        } else {
            $lines[] = $report->finalBaseline->passed ? 'PASS' : 'INVALID';
            $this->appendDetail($lines, $report->finalBaseline);
        }

        $detected = $report->countWithStatus(ProofResult::DETECTED);
        $invalid = $report->countWithStatus(ProofResult::INVALID);
        $lines[] = '';
        $lines[] = $detected . '/' . $report->total() . ' mutations detected'
            . ($invalid === 0 ? '' : ' · ' . $invalid . ' invalid');

        if ($requireDetected) {
            $lines[] = 'Detection requirement';
            $lines[] = $report->countWithStatus(ProofResult::UNDETECTED) === 0 ? 'SATISFIED' : 'FAILED';
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private function appendDetail(array &$lines, ProofEvidence $evidence): void
    {
        if ($evidence->passed) {
            return;
        }

        $detail = $evidence->structuralError ?? $evidence->detail;

        if (is_string($detail) && $detail !== '') {
            $lines[] = 'Detail: ' . $detail;
        }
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
        $absolute = $this->absolute($path);
        $directory = dirname($absolute);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create mutation report directory: ' . $directory);
        }

        $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        if (file_put_contents($absolute, $json) === false) {
            throw new RuntimeException('Cannot write mutation JSON report: ' . $absolute);
        }
    }

    private function absolute(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return $path;
        }

        return $this->root . '/' . $path;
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
  --help                Show this help

Ordinary test selection options such as --id, --filter, --tests, --resources,
--selection and a positional test file target are forwarded to each isolated
test execution. Failure history, evidence reuse, ordinary run reports and
worker internals are disabled or rejected so mutation runs cannot contaminate
ordinary runs.

TEXT;
    }
}
