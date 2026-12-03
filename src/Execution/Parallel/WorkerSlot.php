<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution\Parallel;

use RuntimeException;

use function count;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function hrtime;
use function is_dir;
use function is_file;
use function is_int;
use function is_resource;
use function json_encode;
use function max;
use function mkdir;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_replace;
use function trim;
use function usleep;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_OS_FAMILY;

/**
 * Manages one child worker process and its file-based IPC directory.
 *
 * @internal
 */
final class WorkerSlot
{
    public const string STATUS_STARTING = 'starting';
    public const string STATUS_IDLE = 'idle';
    public const string STATUS_BUSY = 'busy';
    public const string STATUS_STOPPING = 'stopping';
    public const string STATUS_COMPLETED = 'completed';
    public const string STATUS_CRASHED = 'crashed';
    public const string STATUS_TIMED_OUT = 'timed_out';
    public const string STATUS_ABORTED = 'aborted';

    public string $status = self::STATUS_STARTING;

    public int $pid = 0;

    public ?int $exitCode = null;

    public ?string $environment = null;

    public ?string $mutableEnvironment = null;

    /** @var array{startedAtNs: int, lastActivityNs: int, finishedAtNs: ?int} */
    public array $timing;

    /** @var array{cases: int, busyMs: float, helloReceived: bool, doneReceived: bool, workerResources: list<string>, resourceStats: array<string, array{scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}>} */
    public array $metrics = [
        'cases' => 0,
        'busyMs' => 0.0,
        'helloReceived' => false,
        'doneReceived' => false,
        'workerResources' => [],
        'resourceStats' => [],
    ];

    /** @var array{id: int, expectedIds: list<string>, started: array<string, true>, received: array<string, true>}|null */
    public ?array $currentUnit = null;

    /** @var resource|null */
    private mixed $process = null;

    private int $eventsOffset = 0;

    public function __construct(
        public readonly int $id,
        public readonly string $directory,
    ) {
        $now = $this->nowNs();
        $this->timing = [
            'startedAtNs' => $now,
            'lastActivityNs' => $now,
            'finishedAtNs' => null,
        ];
    }

    /** @param array<string, mixed> $job */
    public function prepare(array $job): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create worker directory: ' . $this->directory);
        }

        $json = json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        if (file_put_contents($this->directory . '/job.json', $json) === false) {
            throw new RuntimeException('Cannot write worker job manifest: ' . $this->directory . '/job.json');
        }
    }

    /** @param list<string> $command */
    public function start(array $command, string $cwd): void
    {
        $pipes = [];
        $stdoutPath = $this->directory . '/stdout.log';
        $stderrPath = $this->directory . '/stderr.log';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutPath, 'w'],
            2 => ['file', $stderrPath, 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, $cwd !== '' ? $cwd : null);

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start worker process #' . $this->id . '.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $this->process = $process;
        $now = $this->nowNs();
        $this->timing['startedAtNs'] = $now;
        $this->timing['lastActivityNs'] = $now;
        $info = proc_get_status($process);
        $this->pid = $info['pid'];
    }

    /**
     * @param list<string> $files
     * @param list<string> $expectedIds
     */
    public function dispatchUnit(int $unitId, array $files, array $expectedIds): void
    {
        $this->status = self::STATUS_BUSY;
        $this->currentUnit = [
            'id' => $unitId,
            'expectedIds' => $expectedIds,
            'started' => [],
            'received' => [],
        ];
        $this->timing['lastActivityNs'] = $this->nowNs();

        NdjsonChannel::append($this->directory . '/inbox.ndjson', [
            'v' => WorkerRunner::PROTOCOL_VERSION,
            'type' => 'unit',
            'unitId' => $unitId,
            'files' => $files,
            'expectedIds' => $expectedIds,
        ]);
    }

    public function hasCaseStarted(string $id): bool
    {
        return isset($this->currentUnit['started'][$id]);
    }

    public function hasCaseReceived(string $id): bool
    {
        return isset($this->currentUnit['received'][$id]);
    }

    public function markCaseStarted(string $id): void
    {
        if ($this->currentUnit === null) {
            return;
        }

        $started = $this->currentUnit['started'];
        $started[$id] = true;
        $this->currentUnit['started'] = $started;
    }

    public function markCaseReceived(string $id): void
    {
        if ($this->currentUnit === null) {
            return;
        }

        $received = $this->currentUnit['received'];
        $received[$id] = true;

        $this->currentUnit['received'] = $received;
    }

    public function sendShutdown(): void
    {
        if ($this->status === self::STATUS_STOPPING || $this->isTerminal()) {
            return;
        }

        $this->status = self::STATUS_STOPPING;
        $this->timing['lastActivityNs'] = $this->nowNs();

        NdjsonChannel::append($this->directory . '/inbox.ndjson', [
            'v' => WorkerRunner::PROTOCOL_VERSION,
            'type' => 'shutdown',
        ]);
    }

    /** @return list<string> */
    public function pollEvents(): array
    {
        $lines = NdjsonChannel::readLines($this->directory . '/events.ndjson', $this->eventsOffset);

        if ($lines !== []) {
            $this->timing['lastActivityNs'] = $this->nowNs();
        }

        return $lines;
    }

    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }

        $info = proc_get_status($this->process);

        if (!$info['running'] && $this->exitCode === null) {
            $this->exitCode = $info['exitcode'];
        }

        return $info['running'];
    }

    public function isTerminal(): bool
    {
        return $this->status === self::STATUS_COMPLETED
            || $this->status === self::STATUS_CRASHED
            || $this->status === self::STATUS_TIMED_OUT
            || $this->status === self::STATUS_ABORTED;
    }

    public function collectExitCode(): int
    {
        if (is_resource($this->process)) {
            $info = proc_get_status($this->process);

            if (!$info['running'] && $this->exitCode === null) {
                $this->exitCode = $info['exitcode'];
            }

            $closed = proc_close($this->process);
            $this->process = null;

            if ($this->exitCode === null || $this->exitCode === -1) {
                $this->exitCode = $closed;
            }
        }

        if ($this->timing['finishedAtNs'] === null) {
            $this->timing['finishedAtNs'] = $this->nowNs();
        }

        return $this->exitCode ?? -1;
    }

    public function terminate(): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            proc_terminate($this->process);

            if ($this->pid > 0 && $this->isRunning()) {
                $nullPipes = [];
                $killer = proc_open(
                    ['taskkill', '/F', '/T', '/PID', (string) $this->pid],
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
            }
        } else {
            proc_terminate($this->process, 15);

            for ($attempt = 0; $attempt < 20; $attempt++) {
                if (!$this->isRunning()) {
                    break;
                }

                usleep(5_000);
            }

            if ($this->isRunning() && is_resource($this->process)) {
                proc_terminate($this->process, 9);
            }
        }

        $this->collectExitCode();
    }

    public function lastStderrLine(): string
    {
        $stderrPath = $this->directory . '/stderr.log';

        if (!is_file($stderrPath)) {
            return '';
        }

        $contents = file_get_contents($stderrPath);

        if ($contents === false) {
            return '';
        }

        $trimmed = trim($contents);

        if ($trimmed === '') {
            return '';
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $trimmed));

        for ($index = count($lines) - 1; $index >= 0; $index--) {
            $line = trim($lines[$index]);

            if ($line !== '') {
                return $line;
            }
        }

        return '';
    }

    /**
     * @return array{id: int, pid: int, cases: int, durationMs: float, busyMs: float, idleMs: float, status: string, exitCode: ?int, started: bool}
     */
    public function summary(): array
    {
        $endNs = $this->timing['finishedAtNs'] ?? $this->nowNs();
        $durationMs = max(0.0, ($endNs - $this->timing['startedAtNs']) / 1_000_000);
        $busyMs = max(0.0, $this->metrics['busyMs']);
        $idleMs = max(0.0, $durationMs - $busyMs);

        return [
            'id' => $this->id,
            'pid' => $this->pid,
            'cases' => $this->metrics['cases'],
            'durationMs' => $durationMs,
            'busyMs' => $busyMs,
            'idleMs' => $idleMs,
            'status' => $this->status,
            'exitCode' => is_int($this->exitCode) ? $this->exitCode : null,
            'started' => $this->metrics['helloReceived'],
        ];
    }

    private function nowNs(): int
    {
        return (int) hrtime(true);
    }
}
