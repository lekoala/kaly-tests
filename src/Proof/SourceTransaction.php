<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use RuntimeException;

use function chmod;
use function dirname;
use function fclose;
use function file_get_contents;
use function fileperms;
use function file_put_contents;
use function flock;
use function fopen;
use function fwrite;
use function hash;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function register_shutdown_function;
use function rename;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function getmypid;
use function sprintf;
use function strlen;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const STDERR;

/**
 * Byte-exact source backup, mutation and recovery for one exclusive proof run.
 *
 * The journal is written before the mutation. A later proof invocation can
 * therefore recover after a hard interruption without using Git or assuming
 * that the workspace was clean beforehand.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class SourceTransaction
{
    private readonly string $proofDir;

    /** @var resource|null */
    private mixed $lockHandle = null;

    /** @var array{file: string, backup: string, originalHash: string, mutatedHash: string}|null */
    private ?array $active = null;

    private bool $shutdownRegistered = false;

    public function __construct(string $root)
    {
        $this->proofDir = rtrim($root, '/') . '/.kaly-tests/proof';
    }

    public function __destruct()
    {
        $this->release();
    }

    public function directory(): string
    {
        return $this->proofDir;
    }

    public function hasActiveTransaction(): bool
    {
        return $this->active !== null;
    }

    public function acquire(): void
    {
        if (is_resource($this->lockHandle)) {
            return;
        }

        if (!is_dir($this->proofDir) && !mkdir($this->proofDir, 0o777, true) && !is_dir($this->proofDir)) {
            throw new RuntimeException('Cannot create proof state directory: ' . $this->proofDir);
        }

        $handle = fopen($this->proofDir . '/proof.lock', 'c');

        if ($handle === false) {
            throw new RuntimeException('Cannot open proof lock: ' . $this->proofDir . '/proof.lock');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException('Another kaly-tests mutation process already uses this workspace.');
        }

        $this->lockHandle = $handle;
        $this->registerShutdownRestore();
        $this->recoverInterrupted();
    }

    public function release(): void
    {
        if (!is_resource($this->lockHandle)) {
            return;
        }

        flock($this->lockHandle, LOCK_UN);
        fclose($this->lockHandle);
        $this->lockHandle = null;
    }

    public function apply(Challenge $challenge): void
    {
        if ($this->active !== null) {
            throw new RuntimeException('A proof source transaction is already active.');
        }

        $source = $this->readBytes($challenge->file);
        $mutated = $challenge->applyTo($source);
        $backup = $this->proofDir . '/original.bin';
        $state = [
            'file' => $challenge->file,
            'backup' => $backup,
            'originalHash' => hash('sha256', $source),
            'mutatedHash' => hash('sha256', $mutated),
        ];

        $this->writeBytes($backup, $source);
        $this->writeJournal($state);

        // Mark the transaction active before touching the source: a failed or
        // partial write is still recoverable through the shutdown hook or the
        // next proof invocation.
        $this->active = $state;

        if (hash('sha256', $this->readBytes($challenge->file)) !== $state['originalHash']) {
            throw new RuntimeException('Refusing to mutate ' . $challenge->file . ' because it changed while the proof was prepared.');
        }

        $this->replaceBytesAtomically($challenge->file, $mutated);

        if (hash('sha256', $this->readBytes($challenge->file)) !== $state['mutatedHash']) {
            throw new RuntimeException('The mutated source could not be verified after writing: ' . $challenge->file);
        }
    }

    public function restore(): void
    {
        if ($this->active === null) {
            return;
        }

        $this->restoreState($this->active);
        $this->active = null;
    }

    private function recoverInterrupted(): void
    {
        $journal = $this->proofDir . '/transaction.json';

        if (!is_file($journal)) {
            return;
        }

        $decoded = json_decode($this->readBytes($journal), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded)
            || !is_string($decoded['file'] ?? null)
            || !is_string($decoded['backup'] ?? null)
            || !is_string($decoded['originalHash'] ?? null)
            || !is_string($decoded['mutatedHash'] ?? null)
        ) {
            throw new RuntimeException('The interrupted proof transaction journal is invalid: ' . $journal);
        }

        $state = [
            'file' => $decoded['file'],
            'backup' => $decoded['backup'],
            'originalHash' => $decoded['originalHash'],
            'mutatedHash' => $decoded['mutatedHash'],
        ];
        $this->restoreState($state);
    }

    /** @param array{file: string, backup: string, originalHash: string, mutatedHash: string} $state */
    private function restoreState(array $state): void
    {
        if (!is_file($state['file'])) {
            throw new RuntimeException(
                'Cannot restore an interrupted proof because the source file is missing: ' . $state['file'],
            );
        }

        $current = $this->readBytes($state['file']);
        $currentHash = hash('sha256', $current);

        if ($currentHash === $state['mutatedHash']) {
            $original = $this->readBytes($state['backup']);

            if (hash('sha256', $original) !== $state['originalHash']) {
                throw new RuntimeException(
                    'Cannot restore ' . $state['file'] . ' because the proof backup is corrupted: ' . $state['backup'],
                );
            }

            $this->replaceBytesAtomically($state['file'], $original);
            $restoredHash = hash('sha256', $this->readBytes($state['file']));

            if ($restoredHash !== $state['originalHash']) {
                throw new RuntimeException('The restored source could not be verified: ' . $state['file']);
            }
        } elseif ($currentHash !== $state['originalHash']) {
            throw new RuntimeException(sprintf(
                'Refusing to restore %s because it changed concurrently. The byte-exact original is preserved at %s.',
                $state['file'],
                $state['backup'],
            ));
        }

        $this->removeIfExists($this->proofDir . '/transaction.json');
        $this->removeIfExists($state['backup']);
    }

    /** @param array{file: string, backup: string, originalHash: string, mutatedHash: string} $state */
    private function writeJournal(array $state): void
    {
        $journal = $this->proofDir . '/transaction.json';
        $temporary = $this->proofDir . '/transaction.json.tmp';
        $this->writeBytes($temporary, json_encode($state, JSON_THROW_ON_ERROR));

        if (!rename($temporary, $journal)) {
            throw new RuntimeException('Cannot publish proof transaction journal: ' . $journal);
        }
    }

    private function readBytes(string $path): string
    {
        set_error_handler(static fn (): bool => true);

        try {
            $contents = file_get_contents($path);
        } finally {
            restore_error_handler();
        }

        if ($contents === false) {
            throw new RuntimeException('Cannot read file: ' . $path);
        }

        return $contents;
    }

    private function writeBytes(string $path, string $contents): void
    {
        set_error_handler(static fn (): bool => true);

        try {
            $written = file_put_contents($path, $contents, LOCK_EX);
        } finally {
            restore_error_handler();
        }

        if ($written === false || $written !== strlen($contents)) {
            throw new RuntimeException('Cannot write file completely: ' . $path);
        }
    }

    private function replaceBytesAtomically(string $path, string $contents): void
    {
        $temporary = dirname($path) . '/.kaly-proof-' . getmypid() . '.tmp';
        $permissions = fileperms($path);

        try {
            $this->writeBytes($temporary, $contents);
        } catch (RuntimeException $exception) {
            $this->removeIfExists($temporary);

            throw $exception;
        }

        if ($permissions !== false) {
            set_error_handler(static fn (): bool => true);

            try {
                chmod($temporary, $permissions & 0o777);
            } finally {
                restore_error_handler();
            }
        }

        if ($this->readBytes($temporary) !== $contents) {
            $this->removeIfExists($temporary);

            throw new RuntimeException('The temporary source replacement could not be verified: ' . $path);
        }

        set_error_handler(static fn (): bool => true);

        try {
            $renamed = rename($temporary, $path);
        } finally {
            restore_error_handler();
        }

        if (!$renamed) {
            $this->removeIfExists($temporary);

            throw new RuntimeException('Cannot atomically replace source file: ' . $path);
        }
    }

    private function removeIfExists(string $path): void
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
            throw new RuntimeException('Cannot remove proof state file: ' . $path);
        }
    }

    private function registerShutdownRestore(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            if ($this->active === null) {
                return;
            }

            try {
                $this->restore();
            } catch (RuntimeException $exception) {
                fwrite(STDERR, 'kaly-tests mutation: ' . $exception->getMessage() . "\n");
            }
        });
    }
}
