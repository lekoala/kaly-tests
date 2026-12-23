<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use InvalidArgumentException;
use Kaly\Tests\Filesystem\AtomicFileWriter;
use Kaly\Tests\Selection\GitChanges;
use RuntimeException;
use Throwable;

use function dirname;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function function_exists;
use function fwrite;
use function is_dir;
use function is_file;
use function is_resource;
use function mkdir;
use function pcntl_async_signals;
use function pcntl_signal;
use function realpath;
use function register_shutdown_function;
use function sprintf;

use const LOCK_EX;
use const LOCK_NB;
use const SIGINT;
use const SIGTERM;
use const STDERR;

/**
 * Mutates and restores one source file during an exclusive proof run.
 *
 * The original bytes stay in memory. A proof only starts when the Git index
 * holds the same content, so a hard interruption leaves a visible, recoverable
 * Git change instead of requiring a private journal.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class SourceTransaction
{
    public const STATE_DIRECTORY = '.kaly-tests/proof';

    private readonly string $file;

    private readonly string $original;

    /** Content currently expected on disk, or null when no mutation is applied. */
    private ?string $mutated = null;

    /** @var resource Held for the lifetime of the transaction */
    private readonly mixed $lockHandle;

    public function __construct(string $root, string $file)
    {
        $path = realpath($file);

        if ($path === false) {
            throw new InvalidArgumentException('Cannot resolve mutation source file: ' . $file);
        }

        $this->file = $path;
        $this->lockHandle = $this->lock($root . '/' . self::STATE_DIRECTORY);
        $this->original = $this->read();
        $this->assertRecoverable($this->original);
        $this->restoreOnExit();
    }

    public function __destruct()
    {
        if (is_resource($this->lockHandle)) {
            fclose($this->lockHandle);
        }
    }

    public function hasActiveMutation(): bool
    {
        return $this->mutated !== null;
    }

    public function apply(Challenge $challenge): void
    {
        if ($this->read() !== $this->original) {
            throw new RuntimeException('Refusing to mutate ' . $this->file . ' because it changed during the proof.');
        }

        $this->mutated = $challenge->applyTo($this->original);
        AtomicFileWriter::write($this->file, $this->mutated, 'mutated source');
    }

    public function restore(): void
    {
        if ($this->mutated === null) {
            return;
        }

        $current = $this->read();

        if ($current !== $this->original && $current !== $this->mutated) {
            throw new RuntimeException(sprintf(
                'Refusing to restore %s because it changed concurrently and may still contain a mutation. Review it with git diff.',
                $this->file,
            ));
        }

        AtomicFileWriter::write($this->file, $this->original, 'restored source');

        if ($this->read() !== $this->original) {
            throw new RuntimeException('The restored source could not be verified: ' . $this->file);
        }

        $this->mutated = null;
    }

    /** @return resource */
    private function lock(string $directory): mixed
    {
        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create proof state directory: ' . $directory);
        }

        $handle = fopen($directory . '/proof.lock', 'c');

        if ($handle === false) {
            throw new RuntimeException('Cannot open proof lock: ' . $directory . '/proof.lock');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException('Another kaly-tests mutation process already uses this workspace.');
        }

        return $handle;
    }

    private function assertRecoverable(string $original): void
    {
        $git = new GitChanges();

        if (!$git->isRepository(dirname($this->file))) {
            throw new InvalidArgumentException(
                'Mutation proof requires a Git repository, so that an interrupted run stays recoverable.',
            );
        }

        if (!$git->canRestore($this->file, $original)) {
            throw new InvalidArgumentException(sprintf(
                '%s is not recoverable byte for byte from the Git index or uses a Git assume-unchanged/skip-worktree flag. '
                . 'Review it with git diff and git ls-files -v: an interrupted proof may have left a mutation. '
                . 'Then reconcile it with git add or git restore, adjusting text conversion and clearing those flags when needed.',
                $this->file,
            ));
        }
    }

    private function read(): string
    {
        $contents = is_file($this->file) ? file_get_contents($this->file) : false;

        if ($contents === false) {
            throw new RuntimeException('Cannot read mutation source file: ' . $this->file);
        }

        return $contents;
    }

    private function restoreOnExit(): void
    {
        register_shutdown_function(function (): void {
            try {
                $this->restore();
            } catch (Throwable $exception) {
                fwrite(STDERR, 'kaly-tests mutation: ' . $exception->getMessage() . "\n");
            }
        });

        // PHP skips shutdown functions when a signal kills the process. Where
        // pcntl is missing, Git remains the recovery path.
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static fn (): never => exit(130));
            pcntl_signal(SIGTERM, static fn (): never => exit(143));
        }
    }
}
