<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Execution\TestStatus;

use function array_fill_keys;
use function array_keys;
use function array_unique;
use function array_values;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function rtrim;
use function sort;
use function str_replace;
use function str_starts_with;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Minimal failure history for --changed.
 *
 * It never stores successes and never skips a test. It only remembers test ids
 * that failed (or stayed risky) so the next --changed run reintegrates them
 * even if the current diff no longer points at their file.
 *
 * @internal
 */
final class FailedHistory
{
    public ?string $warning = null;

    /** @var list<string>|null */
    private ?array $ids = null;

    public function __construct(private readonly string $path) {}

    /** @return list<string> */
    public function testIds(): array
    {
        if ($this->ids !== null) {
            return $this->ids;
        }

        if (!is_file($this->path)) {
            return $this->ids = [];
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);

        if (!is_array($decoded) || !is_array($decoded['failed'] ?? null)) {
            $this->warning = 'Ignoring invalid failure history: ' . $this->path;

            return $this->ids = [];
        }

        $ids = [];

        foreach ($decoded['failed'] as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return $this->ids = array_values(array_unique($ids));
    }

    /** @param array<string, TestStatus> $statuses */
    public function update(array $statuses, bool $allowRisky): void
    {
        $failed = array_fill_keys($this->testIds(), true);

        foreach ($statuses as $id => $status) {
            if ($status === TestStatus::Passed) {
                unset($failed[$id]);

                continue;
            }

            if ($status === TestStatus::Failed || $status === TestStatus::Error) {
                $failed[$id] = true;

                continue;
            }

            if ($status === TestStatus::Risky) {
                if ($allowRisky) {
                    unset($failed[$id]);
                } else {
                    $failed[$id] = true;
                }
            }
        }

        $this->ids = array_keys($failed);
        sort($this->ids);
        $this->write();
    }

    /**
     * Removes ids whose test file no longer exists.
     *
     * @return list<string> Removed ids
     */
    public function pruneMissingFiles(string $root): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $kept = [];
        $removed = [];

        foreach ($this->testIds() as $id) {
            $file = explode('::', $id, 2)[0];

            if (is_file($root . '/' . $file)) {
                $kept[] = $id;
            } else {
                $removed[] = $id;
            }
        }

        if ($removed !== []) {
            $this->ids = $kept;
            $this->write();
        }

        return $removed;
    }

    /**
     * Removes ids whose file was discovered but whose declaration disappeared.
     *
     * This covers a renamed test method inside an existing file. Ids belonging
     * to files that were not discovered (for example unselected by --changed)
     * are kept.
     *
     * @param list<string> $discoveredFiles
     * @param list<string> $baseIds
     * @return list<string> Removed ids
     */
    public function pruneUnknownTests(array $discoveredFiles, array $baseIds): array
    {
        $files = array_fill_keys($discoveredFiles, true);
        $kept = [];
        $removed = [];

        foreach ($this->testIds() as $id) {
            $file = explode('::', $id, 2)[0];

            if (!isset($files[$file])) {
                $kept[] = $id;

                continue;
            }

            $known = false;

            foreach ($baseIds as $baseId) {
                if ($id === $baseId || str_starts_with($id, $baseId . '::')) {
                    $known = true;
                    break;
                }
            }

            if ($known) {
                $kept[] = $id;
            } else {
                $removed[] = $id;
            }
        }

        if ($removed !== []) {
            $this->ids = $kept;
            $this->write();
        }

        return $removed;
    }

    private function write(): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        $ids = $this->ids ?? [];
        sort($ids);

        file_put_contents(
            $this->path,
            json_encode(['version' => 1, 'failed' => $ids], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        );
    }
}
