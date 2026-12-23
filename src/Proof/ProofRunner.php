<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_key_exists;
use function bin2hex;
use function array_merge;
use function count;
use function explode;
use function fclose;
use function file_get_contents;
use function function_exists;
use function getmypid;
use function implode;
use function is_array;
use function is_file;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function microtime;
use function pcntl_async_signals;
use function pcntl_signal;
use function proc_close;
use function proc_get_status;
use function proc_terminate;
use function preg_match;
use function preg_split;
use function proc_open;
use function random_bytes;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_contents;
use function strlen;
use function strtoupper;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const PHP_OS_FAMILY;
use const SIGINT;
use const SIGTERM;

/**
 * Orchestrates baseline, independent mutations, restoration and final baseline.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class ProofRunner
{
    private readonly string $processToken;

    /** @var resource|null */
    private mixed $activeProcess = null;

    private int $activeProcessPid = 0;

    /**
     * @param list<string> $runnerArgs Ordinary kaly-tests selection and configuration arguments
     */
    public function __construct(
        private readonly string $root,
        private readonly string $binaryPath,
        private readonly array $runnerArgs,
        private readonly SourceTransaction $transaction,
        private readonly int $timeoutSeconds = 30,
    ) {
        $this->processToken = getmypid() . '-' . bin2hex(random_bytes(6));
    }

    /**
     * @param list<Challenge> $challenges
     * @param (callable(string, object): void)|null $progress
     */
    public function run(array $challenges, ?callable $progress = null): ProofReport
    {
        if ($challenges === []) {
            throw new InvalidArgumentException('No proof challenges were generated.');
        }

        if ($this->timeoutSeconds < 1) {
            throw new InvalidArgumentException('Mutation proof requires a positive process timeout.');
        }

        $this->registerInterruptHandlers();
        $baseline = $this->executeTests($this->runnerArgs, 0);

        if ($progress !== null) {
            $progress('baseline', $baseline);
        }

        $results = [];
        $restorationVerified = true;
        $finalBaseline = null;

        if ($baseline->passed) {
            foreach ($challenges as $index => $challenge) {
                try {
                    $result = $this->evaluateChallenge($challenge, $index + 1, $baseline);
                } catch (Throwable $exception) {
                    $result = new ProofResult(
                        $challenge,
                        ProofResult::INVALID,
                        detail: $exception->getMessage(),
                    );
                }

                $results[] = $result;

                if ($progress !== null) {
                    $progress('mutation', $result);
                }

                if ($this->transaction->hasActiveMutation()) {
                    // The mutation could not be restored safely. Continuing
                    // would make every following result meaningless.
                    $restorationVerified = false;
                    break;
                }
            }

            if ($restorationVerified) {
                $finalBaseline = $this->executeTests($this->runnerArgs, 1_000_000);
                $finalComparisonError = $this->finalBaselineError($baseline, $finalBaseline);

                if ($finalComparisonError !== null) {
                    $finalBaseline = $this->invalidateEvidence($finalBaseline, $finalComparisonError);
                }

                if ($progress !== null) {
                    $progress('final', $finalBaseline);
                }
            }
        }

        return new ProofReport(
            $baseline,
            $finalBaseline,
            $restorationVerified,
            $results,
            $baseline->passed
                && $restorationVerified
                && ($finalBaseline?->passed ?? false)
                && $this->invalidCount($results) === 0,
        );
    }

    private function evaluateChallenge(Challenge $challenge, int $sequence, ProofEvidence $baseline): ProofResult
    {
        $this->transaction->apply($challenge);

        try {
            if (!$this->lintFile($challenge->file)) {
                return new ProofResult(
                    $challenge,
                    ProofResult::INVALID,
                    detail: 'The mutation does not produce valid PHP syntax.',
                );
            }

            $evidence = $this->executeTests($this->runnerArgs, $sequence);

            if ($evidence->structuralError !== null) {
                return new ProofResult(
                    $challenge,
                    ProofResult::INVALID,
                    detail: $evidence->structuralError . $this->suffixDetail($evidence->detail),
                );
            }

            $comparisonError = $this->mutationComparisonError($baseline, $evidence);

            if ($comparisonError !== null) {
                return new ProofResult(
                    $challenge,
                    ProofResult::INVALID,
                    detail: $comparisonError . $this->suffixDetail($evidence->detail),
                );
            }

            if ($evidence->witnessId !== null) {
                return new ProofResult(
                    $challenge,
                    ProofResult::DETECTED,
                    $evidence->witnessId,
                    $evidence->witnessMessage,
                );
            }

            if ($evidence->exitCode === 0) {
                return new ProofResult($challenge, ProofResult::UNDETECTED);
            }

            return new ProofResult(
                $challenge,
                ProofResult::INVALID,
                detail: 'The test run failed without a behavioral failure witness.' . $this->suffixDetail($evidence->detail),
            );
        } finally {
            $this->transaction->restore();
        }
    }

    private function mutationComparisonError(ProofEvidence $baseline, ProofEvidence $evidence): ?string
    {
        $inventoryError = $this->inventoryError($baseline, $evidence);

        if ($inventoryError !== null) {
            return $inventoryError;
        }

        foreach ($baseline->caseStatuses as $id => $baselineStatus) {
            $mutantStatus = $evidence->caseStatuses[$id];

            if ($baselineStatus !== 'passed') {
                if ($mutantStatus !== $baselineStatus) {
                    return 'The mutation changed the status of non-passing baseline case ' . $id . '.';
                }

                continue;
            }

            if ($mutantStatus === 'passed') {
                continue;
            }

            if ($mutantStatus === 'failed' && ($evidence->failureKinds[$id] ?? null) === 'test-assertion') {
                continue;
            }

            return 'The mutation changed case ' . $id . ' to non-behavioral status ' . $mutantStatus . '.';
        }

        return null;
    }

    private function finalBaselineError(ProofEvidence $baseline, ProofEvidence $finalBaseline): ?string
    {
        $inventoryError = $this->inventoryError($baseline, $finalBaseline);

        if ($inventoryError !== null) {
            return 'The final baseline inventory differs from the initial baseline: ' . $inventoryError;
        }

        foreach ($baseline->caseStatuses as $id => $status) {
            if ($finalBaseline->caseStatuses[$id] !== $status) {
                return 'The final baseline status differs for case ' . $id . '.';
            }
        }

        return null;
    }

    private function inventoryError(ProofEvidence $expected, ProofEvidence $actual): ?string
    {
        foreach ($expected->caseStatuses as $id => $_status) {
            if (!array_key_exists($id, $actual->caseStatuses)) {
                return 'Missing test case ' . $id . '.';
            }
        }

        foreach ($actual->caseStatuses as $id => $_status) {
            if (!array_key_exists($id, $expected->caseStatuses)) {
                return 'Unexpected test case ' . $id . '.';
            }
        }

        return null;
    }

    private function invalidateEvidence(ProofEvidence $evidence, string $structuralError): ProofEvidence
    {
        return new ProofEvidence(
            $evidence->exitCode,
            $evidence->testCount,
            false,
            $structuralError,
            null,
            null,
            $evidence->detail,
            $evidence->caseStatuses,
            $evidence->failureKinds,
            $evidence->executedFiles,
        );
    }

    /** @param list<string> $args */
    private function executeTests(array $args, int $sequence): ProofEvidence
    {
        $reportPath = $this->root . '/' . SourceTransaction::STATE_DIRECTORY . '/run-' . $this->processToken . '-' . $sequence . '.json';
        $this->removeFile($reportPath);
        $command = array_merge(
            [PHP_BINARY, '-d', 'opcache.enable_cli=0', $this->binaryPath],
            $args,
            ['--workers=1', '--json=' . $reportPath],
        );
        $process = $this->runProcess($command, $this->timeoutSeconds);
        $report = null;
        $reportError = null;

        if (is_file($reportPath)) {
            try {
                $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);

                if (is_array($decoded)) {
                    /** @var array<string, mixed> $report */
                    $report = $decoded;
                }
            } catch (Throwable $exception) {
                $reportError = $exception->getMessage();
            }

            $this->removeFile($reportPath);
        }

        $firstProblem = null;
        $structuralError = null;
        $witnessId = null;
        $witnessMessage = null;
        $testCount = 0;
        /** @var array<string, string> $caseStatuses */
        $caseStatuses = [];
        /** @var array<string, ?string> $failureKinds */
        $failureKinds = [];
        /** @var array<string, true> $executedFiles */
        $executedFiles = [];

        if ($report === null) {
            $structuralError = $process['exit'] === 124
                ? 'The test run exceeded the mutation process timeout.'
                : 'The test runner did not produce a valid JSON report.'
                    . ($reportError === null ? '' : ' ' . $reportError);
        } else {
            foreach (['planningErrors', 'runtimeErrors', 'missing'] as $key) {
                $errors = $report[$key] ?? [];

                if (is_array($errors) && $errors !== []) {
                    $structuralError = 'The test run is structurally invalid (' . $key . ').';
                    $error = $errors[0] ?? null;

                    if (is_array($error) && is_string($error['id'] ?? null) && is_string($error['message'] ?? null)) {
                        $firstProblem = $error['id'] . ': ' . $error['message'];
                    } elseif (is_string($error)) {
                        $firstProblem = 'MISSING ' . $error . ': planned case produced no result';
                    }

                    break;
                }
            }

            $tests = $report['tests'] ?? null;

            if (!is_array($tests) || $tests === []) {
                $structuralError ??= 'The test run executed no test cases.';
            } else {
                $testCount = count($tests);
                $passedCases = 0;
                $riskyCases = 0;

                foreach ($tests as $test) {
                    if (!is_array($test) || !is_string($test['id'] ?? null) || !is_string($test['status'] ?? null)) {
                        continue;
                    }

                    $id = $test['id'];
                    $status = $test['status'];
                    $failureKind = is_string($test['failureKind'] ?? null) ? $test['failureKind'] : null;

                    if (array_key_exists($id, $caseStatuses)) {
                        $structuralError ??= 'The JSON report contains duplicate test case identities.';
                        continue;
                    }

                    $caseStatuses[$id] = $status;
                    $failureKinds[$id] = $failureKind;

                    foreach (['definitionLocation', 'callbackLocation'] as $locationKey) {
                        $location = $test[$locationKey] ?? null;

                        if (is_array($location) && is_string($location['file'] ?? null)) {
                            $executedFiles[$location['file']] = true;
                        }
                    }

                    if ($status === 'passed') {
                        $passedCases++;
                    }

                    if ($firstProblem === null && $status !== 'passed' && $status !== 'skipped') {
                        $message = is_string($test['message'] ?? null) ? $test['message'] : '';
                        $firstProblem = strtoupper($status) . ' ' . $id . ': ' . $message;
                    }

                    if ($status === 'risky') {
                        $riskyCases++;
                    }

                    if ($status === 'failed' && $failureKind === 'test-assertion' && $witnessId === null) {
                        $witnessId = $id;
                        $witnessMessage = is_string($test['message'] ?? null) ? $test['message'] : null;
                    }
                }

                if ($witnessId === null && $riskyCases > 0) {
                    $structuralError ??= 'The test run contains risky cases without assertions.';
                } elseif ($witnessId === null && $passedCases === 0) {
                    $structuralError ??= 'The test run contains no passing behavioral test case.';
                }
            }
        }

        return new ProofEvidence(
            $process['exit'],
            $testCount,
            $structuralError === null && $process['exit'] === 0,
            $structuralError,
            $witnessId,
            $witnessMessage,
            $this->boundedDetail($firstProblem ?? $process['stderr'] . "\n" . $process['stdout']),
            $caseStatuses,
            $failureKinds,
            array_keys($executedFiles),
        );
    }

    private function lintFile(string $file): bool
    {
        $result = $this->runProcess([PHP_BINARY, '-l', $file], 10);

        return $result['exit'] === 0;
    }

    /**
     * Runs a process without pipe-buffer deadlocks.
     *
     * @param list<string> $command
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runProcess(array $command, ?int $timeoutSeconds = null): array
    {
        $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-proof-out-');
        $stderrFile = tempnam(sys_get_temp_dir(), 'kaly-proof-err-');

        if ($stdoutFile === false || $stdoutFile === '' || $stderrFile === false || $stderrFile === '') {
            throw new RuntimeException('Cannot create proof process capture files.');
        }

        $timeoutSeconds ??= $this->timeoutSeconds;
        $pipes = [];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];

        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open(
                $command,
                $descriptors,
                $pipes,
                $this->root !== '' ? $this->root : null,
            );
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            $this->removeFile($stdoutFile);
            $this->removeFile($stderrFile);

            throw new RuntimeException('Cannot start proof process: ' . implode(' ', $command));
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $initialStatus = proc_get_status($process);
        $this->activeProcess = $process;
        $this->activeProcessPid = is_array($initialStatus) && is_int($initialStatus['pid'] ?? null) ? $initialStatus['pid'] : 0;

        try {
            [$exit, $timedOut] = $this->closeProcess($process, $timeoutSeconds);
        } finally {
            $this->activeProcess = null;
            $this->activeProcessPid = 0;
        }
        $stdout = (string) file_get_contents($stdoutFile);
        $stderr = (string) file_get_contents($stderrFile);

        if ($timedOut) {
            $stderr = trim($stderr . "
Mutation proof process exceeded the {$timeoutSeconds} second timeout.");
        }
        $this->removeFile($stdoutFile);
        $this->removeFile($stderrFile);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param resource $process
     * @return array{int, bool}
     */
    private function closeProcess(mixed $process, int $timeoutSeconds): array
    {
        $startedAt = microtime(true);
        $timedOut = false;
        $exitCode = null;

        while (true) {
            $status = proc_get_status($process);

            if (!is_array($status) || !$status['running']) {
                if (is_array($status) && is_int($status['exitcode'] ?? null) && $status['exitcode'] >= 0) {
                    $exitCode = $status['exitcode'];
                }

                break;
            }

            if ((microtime(true) - $startedAt) >= $timeoutSeconds) {
                $timedOut = true;
                $pid = is_array($status) && is_int($status['pid'] ?? null) ? $status['pid'] : 0;
                $this->terminateProcessTree($process, $pid);

                break;
            }

            usleep(20_000);
        }

        $closeExit = proc_close($process);

        if ($exitCode === null && $closeExit >= 0) {
            $exitCode = $closeExit;
        }

        return [$timedOut ? 124 : ($exitCode ?? 1), $timedOut];
    }

    private function registerInterruptHandlers(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = function (int $signal): never {
            $this->terminateActiveProcess();
            exit($signal === SIGINT ? 130 : 143);
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }

    private function terminateActiveProcess(): void
    {
        if (!is_resource($this->activeProcess)) {
            return;
        }

        $this->terminateProcessTree($this->activeProcess, $this->activeProcessPid);
    }

    /**
     * Terminates the timed-out runner and its visible process tree.
     *
     * PHP does not place a proc_open() child in a process group of its own,
     * so POSIX termination enumerates one process listing instead of relying
     * on the optional posix extension. The listing can race with a process
     * spawning another child, and numeric process IDs do not prove identity
     * across a PID reuse race. That best-effort tree cleanup is preferable to
     * killing the supervisor's own process group; direct resource termination
     * still bounds the runner when external signaling is unavailable.
     *
     * @param resource $process
     */
    private function terminateProcessTree(mixed $process, int $pid): void
    {
        if ($pid <= 0) {
            proc_terminate($process, 15);

            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $nullPipes = [];
            $killer = proc_open(
                ['taskkill', '/F', '/T', '/PID', (string) $pid],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $nullPipes,
            );

            if (is_resource($killer)) {
                foreach ($nullPipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_close($killer);
            }

            $status = proc_get_status($process);

            if (is_array($status) && $status['running']) {
                proc_terminate($process);
            }

            return;
        }

        $tree = [$pid, ...$this->descendants($pid)];
        $this->signalProcesses($tree, 'TERM');
        // Tree signaling depends on the external kill utility. Keep direct
        // resource termination as an independent fallback so proc_close()
        // remains bounded when that utility cannot be started.
        proc_terminate($process, 15);
        $deadline = microtime(true) + 0.2;

        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);

            if (!is_array($status) || !$status['running']) {
                break;
            }

            usleep(10_000);
        }

        $status = proc_get_status($process);

        if ($status['running']) {
            proc_terminate($process, 9);
        }

        $this->signalProcesses($tree, 'KILL');
    }

    /**
     * Finds every currently visible descendant of a POSIX process.
     *
     * @return list<int>
     */
    private function descendants(int $root): array
    {
        $pipes = [];
        $listing = proc_open(
            ['ps', '-A', '-o', 'pid=', '-o', 'ppid='],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (!is_resource($listing)) {
            return [];
        }

        if (!isset($pipes[1]) || !is_resource($pipes[1])) {
            proc_close($listing);

            return [];
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($listing);

        /** @var array<int, list<int>> $children */
        $children = [];

        foreach (explode("\n", $output) as $line) {
            $fields = preg_split('/\s+/', trim($line));

            if (is_array($fields) && count($fields) === 2) {
                $children[(int) $fields[1]][] = (int) $fields[0];
            }
        }

        $descendants = [];
        $pending = [$root];
        $seen = [$root => true];

        for ($index = 0; $index < count($pending); $index++) {
            foreach ($children[$pending[$index]] ?? [] as $child) {
                if (isset($seen[$child])) {
                    continue;
                }

                $seen[$child] = true;
                $descendants[] = $child;
                $pending[] = $child;
            }
        }

        return $descendants;
    }

    /**
     * Signals a list of positive process identifiers through the POSIX kill
     * utility. Missing or already exited processes are ignored by that utility.
     *
     * @param list<int> $pids
     * @param 'TERM'|'KILL' $signal
     */
    private function signalProcesses(array $pids, string $signal): void
    {
        $targets = [];

        foreach ($pids as $pid) {
            if ($pid > 0) {
                $targets[] = (string) $pid;
            }
        }

        if ($targets === []) {
            return;
        }

        $pipes = [];
        $kill = proc_open(
            array_merge(['kill', '-' . $signal], $targets),
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (is_resource($kill)) {
            proc_close($kill);
        }
    }

    /** @param list<ProofResult> $results */
    private function invalidCount(array $results): int
    {
        $total = 0;

        foreach ($results as $result) {
            if ($result->status === ProofResult::INVALID) {
                $total++;
            }
        }

        return $total;
    }

    private function boundedDetail(string $detail): ?string
    {
        $detail = trim($detail);

        if ($detail === '') {
            return null;
        }

        if (strlen($detail) > 800) {
            $truncated = substr($detail, 0, 800);

            while ($truncated !== '' && preg_match('//u', $truncated) !== 1) {
                $truncated = substr($truncated, 0, -1);
            }

            return $truncated . '…';
        }

        return $detail;
    }

    private function suffixDetail(?string $detail): string
    {
        return $detail === null ? '' : "\n" . $detail;
    }

    private function removeFile(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        set_error_handler(static fn (): bool => true);

        try {
            $removed = unlink($path);
        } finally {
            restore_error_handler();
        }

        if (!$removed) {
            throw new RuntimeException('Cannot remove proof process file: ' . $path);
        }
    }
}
