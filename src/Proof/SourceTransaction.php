<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use JsonException;
use Kaly\Tests\Definition\TestSource;
use RuntimeException;

use function array_diff;
use function array_keys;
use function bin2hex;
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
use function preg_match;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function rename;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;
use const PHP_OS_FAMILY;
use const STDERR;

/**
 * Byte-exact source backup, mutation and recovery for one exclusive proof run.
 *
 * The journal is written before the mutation. A later proof invocation can
 * therefore recover after a hard interruption without using Git or assuming
 * that the workspace was clean beforehand. The journal is intentionally
 * minimal: the backup location is runner-owned and never configurable by the
 * interrupted state file.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class SourceTransaction
{
    private const JOURNAL_VERSION = 1;

    private readonly string $root;

    private readonly string $proofDir;

    /** @var resource|null */
    private mixed $lockHandle = null;

    /** @var array{file: string, relativeFile: string, originalHash: string, mutatedHash: string}|null */
    private ?array $active = null;

    private bool $shutdownRegistered = false;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->proofDir = $this->root . '/.kaly-tests/proof';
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

        $file = $this->canonicalWorkspaceFile($challenge->file);
        $source = $this->readBytes($file);
        $mutated = $challenge->applyTo($source);
        $state = [
            'file' => $file,
            'relativeFile' => $this->relativeWorkspaceFile($file),
            'originalHash' => hash('sha256', $source),
            'mutatedHash' => hash('sha256', $mutated),
        ];

        $this->writeBytes($this->backupPath(), $source);
        $this->writeJournal([
            'version' => self::JOURNAL_VERSION,
            'file' => $state['relativeFile'],
            'originalHash' => $state['originalHash'],
            'mutatedHash' => $state['mutatedHash'],
        ]);

        // Mark the transaction active before touching the source: a failed or
        // partial write is still recoverable through the shutdown hook or the
        // next proof invocation.
        $this->active = $state;

        if (hash('sha256', $this->readBytes($file)) !== $state['originalHash']) {
            throw new RuntimeException('Refusing to mutate ' . $file . ' because it changed while the proof was prepared.');
        }

        $this->replaceBytesAtomically($file, $mutated);

        if (hash('sha256', $this->readBytes($file)) !== $state['mutatedHash']) {
            throw new RuntimeException('The mutated source could not be verified after writing: ' . $file);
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

        try {
            $decoded = json_decode($this->readBytes($journal), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException($this->invalidJournalMessage($journal), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException($this->invalidJournalMessage($journal));
        }

        $this->restoreState($this->stateFromJournal($decoded, $journal));
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @return array{file: string, relativeFile: string, originalHash: string, mutatedHash: string}
     */
    private function stateFromJournal(array $decoded, string $journal): array
    {
        $required = ['version', 'file', 'originalHash', 'mutatedHash'];
        $keys = array_keys($decoded);

        if (array_diff($required, $keys) !== [] || array_diff($keys, $required) !== []) {
            throw new RuntimeException($this->invalidJournalMessage($journal));
        }

        $file = $decoded['file'];
        $originalHash = $decoded['originalHash'];
        $mutatedHash = $decoded['mutatedHash'];

        if ($decoded['version'] !== self::JOURNAL_VERSION
            || !is_string($file)
            || !is_string($originalHash)
            || !is_string($mutatedHash)
            || !$this->isSha256($originalHash)
            || !$this->isSha256($mutatedHash)
        ) {
            throw new RuntimeException($this->invalidJournalMessage($journal));
        }

        $relativeFile = $this->canonicalRelativeFile($file, $journal);

        return [
            'file' => $this->workspaceRoot() . '/' . $relativeFile,
            'relativeFile' => $relativeFile,
            'originalHash' => $originalHash,
            'mutatedHash' => $mutatedHash,
        ];
    }

    /** @param array{file: string, relativeFile: string, originalHash: string, mutatedHash: string} $state */
    private function restoreState(array $state): void
    {
        if (!is_file($state['file'])) {
            throw new RuntimeException(
                'Cannot restore an interrupted proof because the source file is missing: ' . $state['file'],
            );
        }

        // Resolve the file at restoration time rather than trusting a path or
        // symlink alias recorded in the journal. A link escaping the workspace
        // is outside the automatic recovery contract.
        $file = $this->canonicalWorkspaceFile($state['file']);
        $current = $this->readBytes($file);
        $currentHash = hash('sha256', $current);
        $backup = $this->backupPath();

        if ($currentHash === $state['mutatedHash']) {
            if (!is_file($backup)) {
                throw new RuntimeException(
                    'Cannot restore ' . $file . ' because the proof backup is missing: ' . $backup,
                );
            }

            $original = $this->readBytes($backup);

            if (hash('sha256', $original) !== $state['originalHash']) {
                throw new RuntimeException(
                    'Cannot restore ' . $file . ' because the proof backup is corrupted: ' . $backup,
                );
            }

            $this->replaceBytesAtomically($file, $original);
            $restoredHash = hash('sha256', $this->readBytes($file));

            if ($restoredHash !== $state['originalHash']) {
                throw new RuntimeException('The restored source could not be verified: ' . $file);
            }
        } elseif ($currentHash !== $state['originalHash']) {
            throw new RuntimeException(sprintf(
                'Refusing to restore %s because it changed concurrently. The byte-exact original is preserved at %s.',
                $file,
                $backup,
            ));
        }

        $this->removeIfExists($this->proofDir . '/transaction.json');
        $this->removeIfExists($backup);
    }

    /** @param array{version: int, file: string, originalHash: string, mutatedHash: string} $state */
    private function writeJournal(array $state): void
    {
        $journal = $this->proofDir . '/transaction.json';
        $temporary = $this->proofDir . '/transaction.json.tmp-' . bin2hex(random_bytes(6));
        $this->writeBytes($temporary, json_encode($state, JSON_THROW_ON_ERROR));

        if (!rename($temporary, $journal)) {
            $this->removeIfExists($temporary);

            throw new RuntimeException('Cannot publish proof transaction journal: ' . $journal);
        }
    }

    private function backupPath(): string
    {
        return $this->proofDir . '/original.bin';
    }

    private function workspaceRoot(): string
    {
        $root = realpath($this->root);

        if ($root === false) {
            throw new RuntimeException('Cannot resolve the mutation workspace: ' . $this->root);
        }

        return rtrim(str_replace('\\', '/', $root), '/');
    }

    private function canonicalWorkspaceFile(string $path): string
    {
        $real = realpath($path);

        if ($real === false) {
            throw new RuntimeException('Cannot resolve mutation source file: ' . $path);
        }

        $file = str_replace('\\', '/', $real);
        $root = $this->workspaceRoot();

        if (!$this->withinPath($file, $root)) {
            throw new RuntimeException('Mutation recovery refuses a source file outside the workspace: ' . $file);
        }

        $proofState = $root . '/.kaly-tests/proof';

        if ($this->withinPath($file, $proofState)) {
            throw new RuntimeException('Mutation recovery refuses to treat proof state as a source file: ' . $file);
        }

        return $file;
    }

    private function relativeWorkspaceFile(string $file): string
    {
        $root = $this->workspaceRoot();
        $prefix = PHP_OS_FAMILY === 'Windows' ? strtolower($root) . '/' : $root . '/';
        $candidate = PHP_OS_FAMILY === 'Windows' ? strtolower($file) : $file;

        if (!str_starts_with($candidate, $prefix)) {
            throw new RuntimeException('Mutation source file is outside the workspace: ' . $file);
        }

        return substr($file, strlen($root) + 1);
    }

    private function canonicalRelativeFile(string $file, string $journal): string
    {
        $file = str_replace('\\', '/', $file);

        if ($file === ''
            || str_starts_with($file, '/')
            || preg_match('/^[A-Za-z]:\//', $file) === 1
        ) {
            throw new RuntimeException($this->invalidJournalMessage($journal));
        }

        $canonical = TestSource::canonicalPath($file);

        if ($canonical !== $file
            || $canonical === '..'
            || str_starts_with($canonical, '../')
            || $canonical === '.kaly-tests/proof'
            || str_starts_with($canonical, '.kaly-tests/proof/')
        ) {
            throw new RuntimeException($this->invalidJournalMessage($journal));
        }

        return $canonical;
    }

    private function isSha256(string $hash): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1;
    }

    private function invalidJournalMessage(string $journal): string
    {
        return 'The interrupted proof transaction journal is invalid: ' . $journal
            . '. Automatic recovery is refused; restore the source manually if needed, then remove transaction.json and original.bin.';
    }

    private function withinPath(string $path, string $directory): bool
    {
        $path = str_replace('\\', '/', $path);
        $directory = str_replace('\\', '/', $directory);

        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $directory = strtolower($directory);
        }

        return $path === $directory || str_starts_with($path, rtrim($directory, '/') . '/');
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
        $temporary = dirname($path) . '/.kaly-proof-' . bin2hex(random_bytes(6)) . '.tmp';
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
