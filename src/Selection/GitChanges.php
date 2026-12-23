<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use function array_merge;
use function array_values;
use function count;
use function basename;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function getenv;
use function hrtime;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_resource;
use function min;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;
use function usort;

/**
 * Reads workspace changes from Git.
 *
 * `--changed` uses the porcelain status, which covers staged, unstaged and
 * untracked files. `--changed=REF` adds committed changes since the merge base
 * of REF and HEAD. Renames and copies are parsed from the NUL-separated
 * porcelain output; paths outside the project prefix are ignored.
 *
 * @internal
 */
final class GitChanges
{
    /**
     * Lists the Git-owned workspace inventory below the project root.
     *
     * Paths are emitted relative to that root because Git interprets `-C` as
     * its working directory. Cached paths are retained even when the working
     * tree file was deleted; callers use that presence to detect deletions.
     *
     * @return list<string>
     */
    public function files(string $root): array
    {
        $output = $this->git(
            ['ls-files', '--cached', '--others', '--exclude-standard', '-z'],
            $root,
        );
        $files = [];
        $seen = [];

        foreach (explode("\0", $output) as $path) {
            $path = str_replace('\\', '/', $path);

            if ($path === '' || isset($seen[$path])) {
                continue;
            }

            $seen[$path] = true;
            $files[] = $path;
        }

        usort($files, static fn (string $left, string $right): int => $left <=> $right);

        return $files;
    }

    /**
     * Lists only Git-tracked paths below the project root, including files in
     * initialized submodules when Git can read their index.
     *
     * @return list<string>
     */
    public function trackedFiles(string $root): array
    {
        $output = $this->git(['ls-files', '--cached', '--recurse-submodules', '-z'], $root);
        $files = [];
        $seen = [];

        foreach (explode("\0", $output) as $path) {
            $path = str_replace('\\', '/', $path);

            if ($path === '' || isset($seen[$path])) {
                continue;
            }

            $seen[$path] = true;
            $files[] = $path;
        }

        usort($files, static fn (string $left, string $right): int => $left <=> $right);

        return $files;
    }

    /**
     * Whether the Git index can bring back the expected bytes of one file.
     *
     * A lexical diff is not sufficient here: assume-unchanged and skip-worktree
     * hide modifications, while text normalization can make different worktree
     * bytes compare equal. The proof therefore asks Git to materialize the
     * indexed content exactly as a restore would and refuses entries carrying
     * either flag.
     */
    public function canRestore(string $file, string $expectedBytes): bool
    {
        $directory = dirname($file);
        $path = ':(literal)' . basename($file);
        $preservedEnvironment = ['GIT_INDEX_FILE'];
        $entries = $this->nulSeparatedTokens(
            $this->git(['ls-files', '--cached', '--stage', '-z', '--', $path], $directory, $preservedEnvironment),
        );
        $flaggedEntries = $this->nulSeparatedTokens(
            $this->git(['ls-files', '-v', '-z', '--', $path], $directory, $preservedEnvironment),
        );

        if (count($entries) !== 1 || count($flaggedEntries) !== 1) {
            return false;
        }

        $entryParts = explode("\t", $entries[0], 2);
        $flagParts = explode(' ', $flaggedEntries[0], 2);

        if (count($entryParts) !== 2 || count($flagParts) !== 2 || $flagParts[0] !== 'H') {
            return false;
        }

        $metadata = explode(' ', $entryParts[0]);

        if (count($metadata) !== 3 || $metadata[2] !== '0') {
            return false;
        }

        $repository = trim($this->git(['rev-parse', '--show-toplevel'], $directory, $preservedEnvironment));
        $checkout = $this->nulSeparatedTokens(
            $this->git(['checkout-index', '--temp', '--force', '-z', '--', basename($file)], $directory, $preservedEnvironment),
        );

        if ($repository === '' || count($checkout) !== 1) {
            return false;
        }

        $checkoutParts = explode("\t", $checkout[0], 2);

        if (count($checkoutParts) !== 2 || $checkoutParts[1] !== basename($file)) {
            return false;
        }

        $temporary = $checkoutParts[0];

        if ($temporary === '' || str_contains($temporary, '/') || str_contains($temporary, '\\')) {
            return false;
        }

        $temporaryPath = rtrim(str_replace('\\', '/', $repository), '/') . '/' . $temporary;

        try {
            return is_file($temporaryPath) && file_get_contents($temporaryPath) === $expectedBytes;
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }

    /** @return list<string> */
    private function nulSeparatedTokens(string $output): array
    {
        $tokens = [];

        foreach (explode("\0", $output) as $token) {
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    /**
     * Whether the project root belongs to a Git worktree, without spawning Git.
     */
    public function isRepository(string $root): bool
    {
        try {
            $this->repositoryPrefix($root);

            return true;
        } catch (SelectionError) {
            return false;
        }
    }

    /** @return list<Change> */
    public function read(string $root, ?string $ref = null): array
    {
        $prefix = $this->repositoryPrefix($root);
        /** @var list<Change> $changes */
        $changes = [];

        if ($ref !== null) {
            if (trim($ref) === '') {
                throw new SelectionError('--changed requires a non-empty Git reference.');
            }

            $diff = $this->git(
                ['-c', 'diff.relative=false', 'diff', '--name-status', '-z', '--no-renames', '--end-of-options', trim($ref) . '...HEAD'],
                $root,
            );
            $changes = array_values(array_merge($changes, $this->parseNameStatus($diff, $prefix)));
        }

        $status = $this->git(['status', '--porcelain=v1', '-z', '--untracked-files=all'], $root);
        $changes = array_values(array_merge($changes, $this->parseStatus($status, $prefix)));
        /** @var list<Change> $deduplicated */
        $deduplicated = $this->deduplicate($changes);

        return $deduplicated;
    }

    /**
     * Finds the repository root without spawning Git.
     *
     * The project root may be a subdirectory of the repository. Git returns
     * porcelain paths relative to the repository root, so the prefix is
     * stripped before selection.
     */
    private function repositoryPrefix(string $root): string
    {
        $root = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');
        $current = $root;

        while (true) {
            if (is_dir($current . '/.git') || is_file($current . '/.git')) {
                break;
            }

            $parent = dirname($current);

            if ($parent === $current) {
                throw new SelectionError('Not a Git repository: ' . $root);
            }

            $current = $parent;
        }

        if ($current === $root) {
            return '';
        }

        return substr($root, strlen($current) + 1) . '/';
    }

    /** @return list<Change> */
    private function parseNameStatus(string $output, string $prefix): array
    {
        $tokens = explode("\0", $output);
        $changes = [];
        $count = count($tokens);

        for ($index = 0; $index < $count; $index++) {
            $status = $tokens[$index];

            if ($status === '') {
                continue;
            }

            $path = $tokens[++$index] ?? '';

            if ($path === '') {
                continue;
            }

            $path = $this->stripPrefix($path, $prefix);

            if ($path === null) {
                continue;
            }

            $kind = match (true) {
                str_starts_with($status, 'D') => Change::DELETED,
                str_starts_with($status, 'A') => Change::ADDED,
                default => Change::MODIFIED,
            };

            $changes[] = new Change($path, $kind);
        }

        return $changes;
    }

    /** @return list<Change> */
    private function parseStatus(string $output, string $prefix): array
    {
        $records = explode("\0", $output);
        $changes = [];
        $count = count($records);

        for ($index = 0; $index < $count; $index++) {
            $record = $records[$index];

            if ($record === '') {
                continue;
            }

            $xy = substr($record, 0, 2);
            $path = substr($record, 3);
            $oldPath = null;

            if (str_contains($xy, 'R')) {
                $oldPath = $this->stripPrefix($records[++$index] ?? '', $prefix);
                $status = Change::RENAMED;
            } elseif (str_contains($xy, 'C')) {
                $index++;
                $status = Change::ADDED;
            } elseif ($xy === '??') {
                $status = Change::ADDED;
            } elseif (str_contains($xy, 'D')) {
                $status = Change::DELETED;
            } elseif (str_contains($xy, 'A')) {
                $status = Change::ADDED;
            } else {
                $status = Change::MODIFIED;
            }

            $path = $this->stripPrefix($path, $prefix);

            // A rename that crosses the project boundary is an addition or a
            // deletion from this project's point of view. Dropping the whole
            // record would hide a source deletion and produce a false green.
            if ($status === Change::RENAMED) {
                if ($path === null && $oldPath === null) {
                    continue;
                }

                if ($path === null) {
                    $changes[] = new Change($oldPath, Change::DELETED);

                    continue;
                }

                if ($oldPath === null) {
                    $changes[] = new Change($path, Change::ADDED);

                    continue;
                }

                $changes[] = new Change($path, Change::RENAMED, $oldPath);

                continue;
            }

            if ($path === null) {
                continue;
            }

            $changes[] = new Change($path, $status);
        }

        return $changes;
    }

    private function stripPrefix(string $path, string $prefix): ?string
    {
        $path = str_replace('\\', '/', $path);

        if ($prefix === '') {
            return $path;
        }

        if (!str_starts_with($path, $prefix)) {
            return null;
        }

        return substr($path, strlen($prefix));
    }

    /** @param list<Change> $changes @return list<Change> */
    private function deduplicate(array $changes): array
    {
        $seen = [];
        $unique = [];

        foreach ($changes as $change) {
            $key = $change->status . '|' . $change->path . '|' . ($change->oldPath ?? '');

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $change;
        }

        usort($unique, static function (Change $a, Change $b): int {
            return [$a->path, $a->status] <=> [$b->path, $b->status];
        });

        return $unique;
    }

    /**
     * @param list<string> $preservedEnvironment
     * @return array<string, string>|null
     */
    private function repositoryIsolatedEnvironment(array $preservedEnvironment = []): ?array
    {
        $environment = getenv();

        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_COMMON_DIR', 'GIT_NAMESPACE', 'GIT_PREFIX', 'GIT_EXTERNAL_DIFF'] as $name) {
            if (in_array($name, $preservedEnvironment, true)) {
                continue;
            }

            unset($environment[$name]);
        }

        $environment['PAGER'] = 'cat';
        $environment['GIT_PAGER'] = 'cat';

        return $environment;
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $preservedEnvironment
     */
    private function git(array $arguments, string $root, array $preservedEnvironment = []): string
    {
        $command = array_merge(
            [
                'git',
                '-c', 'core.fsmonitor=false',
                '-c', 'core.pager=cat',
                '-c', 'pager.diff=false',
                '-c', 'diff.external=',
                '-C', rtrim($root, '/\\'),
            ],
            $arguments,
        );
        $stdoutFile = tempnam(sys_get_temp_dir(), 'kaly-git-out-');

        if ($stdoutFile === false || $stdoutFile === '') {
            throw new SelectionError('Cannot create a temporary file for Git.');
        }

        $errorFile = tempnam(sys_get_temp_dir(), 'kaly-git-err-');

        if ($errorFile === false || $errorFile === '') {
            unlink($stdoutFile);

            throw new SelectionError('Cannot create a temporary file for Git.');
        }

        /** @var non-empty-string $stdoutFile */
        /** @var non-empty-string $errorFile */

        try {
            $process = proc_open(
                $command,
                [1 => ['file', $stdoutFile, 'w'], 2 => ['file', $errorFile, 'w']],
                $pipes,
                null,
                $this->repositoryIsolatedEnvironment($preservedEnvironment),
            );

            if (!is_resource($process)) {
                throw new SelectionError('Cannot start Git. Is Git installed and on PATH?');
            }

            $deadline = hrtime(true) + 30_000_000_000;
            $timedOut = false;
            $delayMicroseconds = 500;

            while (true) {
                $status = proc_get_status($process);

                if (!$status['running']) {
                    break;
                }

                if (hrtime(true) >= $deadline) {
                    $timedOut = true;
                    proc_terminate($process);
                    $terminateDeadline = hrtime(true) + 1_000_000_000;
                    $terminateDelayMicroseconds = 500;

                    while (hrtime(true) < $terminateDeadline) {
                        usleep($terminateDelayMicroseconds);
                        $terminateDelayMicroseconds = min(20_000, $terminateDelayMicroseconds * 2);
                        $status = proc_get_status($process);

                        if (!$status['running']) {
                            break;
                        }
                    }

                    if ($status['running']) {
                        proc_terminate($process, 9);
                    }

                    break;
                }

                usleep($delayMicroseconds);
                $delayMicroseconds = min(20_000, $delayMicroseconds * 2);
            }

            $exitCode = proc_close($process);
            $stdout = (string) file_get_contents($stdoutFile);
            $stderr = (string) file_get_contents($errorFile);
        } finally {
            if (is_file($stdoutFile)) {
                unlink($stdoutFile);
            }

            if (is_file($errorFile)) {
                unlink($errorFile);
            }
        }

        if ($timedOut) {
            throw new SelectionError('Git command timed out after 30 seconds: ' . implode(' ', $command));
        }

        if ($exitCode !== 0) {
            throw new SelectionError(sprintf(
                'Git command failed (exit %d): %s%s',
                $exitCode,
                implode(' ', $command),
                trim($stderr) === '' ? '' : "\n" . trim($stderr),
            ));
        }

        return $stdout;
    }
}
