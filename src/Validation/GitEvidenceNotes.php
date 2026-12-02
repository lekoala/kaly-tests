<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use InvalidArgumentException;

use function array_merge;
use function fclose;
use function file_get_contents;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function restore_error_handler;
use function rtrim;
use function set_error_handler;
use function sprintf;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

/**
 * Reads validation evidence from Git notes without fetching or writing.
 *
 * @internal
 */
final class GitEvidenceNotes
{
    private const string NOTES_REF = 'kaly-tests';

    public function load(string $root, string $reference): EvidenceDocument
    {
        $commit = $this->resolveCommit($root, $reference);
        $note = $this->git(['notes', '--ref=' . self::NOTES_REF, 'show', $commit], $root);

        if ($note['exit'] !== 0) {
            return new EvidenceDocument(
                $commit,
                [],
                'no validation note found for ' . $commit . ' in refs/notes/' . self::NOTES_REF,
            );
        }

        $decoded = EvidenceManifest::decode($note['stdout'], $commit);

        if ($decoded === null) {
            return new EvidenceDocument(
                $commit,
                [],
                'validation note for ' . $commit . ' is missing, corrupt or incompatible; executing reusable cases',
            );
        }

        return new EvidenceDocument($commit, $decoded['cases'], null, $decoded['producer']);
    }

    public function resolveCommit(string $root, string $reference): string
    {
        $reference = trim($reference);

        if ($reference === '') {
            throw new InvalidArgumentException('--reuse-from requires a non-empty Git reference.');
        }

        $resolved = $this->git(
            ['rev-parse', '--verify', '--end-of-options', $reference . '^{commit}'],
            $root,
        );

        $commit = trim($resolved['stdout']);

        if ($resolved['exit'] !== 0 || preg_match('/^[0-9a-f]{40,64}$/', $commit) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '--reuse-from does not resolve to a Git commit: %s%s',
                $reference,
                trim($resolved['stderr']) === '' ? '' : ' (' . trim($resolved['stderr']) . ')',
            ));
        }

        return $commit;
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function git(array $arguments, string $root): array
    {
        $pipes = [];
        $command = array_merge(['git', '-C', rtrim($root, '/\\')], $arguments);
        $errorFile = tempnam(sys_get_temp_dir(), 'kaly-validation-git-');

        if ($errorFile === false || $errorFile === '') {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'Cannot create a temporary file for Git.'];
        }

        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']],
                $pipes,
            );
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            unlink($errorFile);

            return ['exit' => 127, 'stdout' => '', 'stderr' => 'Cannot start Git. Is Git installed and on PATH?'];
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        if (!isset($pipes[1]) || !is_resource($pipes[1])) {
            unlink($errorFile);

            return ['exit' => 127, 'stdout' => '', 'stderr' => 'Cannot read the Git output stream.'];
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        $stderr = (string) file_get_contents($errorFile);
        unlink($errorFile);

        return ['exit' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
