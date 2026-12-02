<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Kaly\Tests\Execution\TestResult;
use Throwable;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function unlink;

/**
 * Collects fresh executions and carried-forward evidence for a manifest.
 *
 * The builder never writes Git notes. It only produces a local artifact that
 * explicit CI automation may attach and publish.
 *
 * @internal
 */
final class EvidenceManifestBuilder
{
    /** @var array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>> */
    private array $cases = [];

    /** @param array{assertions: int, provenance: array{commit: string, producer: string}} $record */
    public function carryForward(string $key, string $caseId, array $record): void
    {
        $this->cases[$caseId][$key] = $record;
    }

    public function recordExecution(string $key, string $caseId, TestResult $result, string $commit, string $producer): void
    {
        $this->cases[$caseId][$key] = [
            'assertions' => $result->assertions,
            'provenance' => ['commit' => $commit, 'producer' => $producer],
        ];
    }

    public function writeTo(string $path, string $commit, string $producer): bool
    {
        $contents = EvidenceManifest::encode($commit, $producer, $this->cases);

        if ($contents === null) {
            return false;
        }

        $directory = dirname($path);
        set_error_handler(static fn (): bool => true);

        try {
            if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
                return false;
            }

            $temporary = $directory . '/evidence-' . bin2hex(random_bytes(6)) . '.tmp';

            if (file_put_contents($temporary, $contents) === false) {
                return false;
            }

            if (!rename($temporary, $path)) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }

                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
