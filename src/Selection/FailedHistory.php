<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Execution\TestStatus;

use function array_fill_keys;
use function array_keys;
use function array_merge;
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
 * It never stores successes and never skips a test. It remembers test ids that
 * failed (or stayed risky), and separately remembers tests whose planning
 * failed, so the next --changed run reintegrates them even if the current diff
 * no longer points at their file. A planning entry is cleared as soon as the
 * test plans successfully again.
 *
 * @internal
 */
final class FailedHistory
{
    public ?string $warning = null;

    /** @var list<string>|null */
    private ?array $ids = null;

    /** @var list<string>|null */
    private ?array $planningIds = null;

    public function __construct(private readonly string $path) {}

    /** @return list<string> */
    public function testIds(): array
    {
        $this->load();
        $ids = $this->ids ?? [];
        $planning = $this->planningIds ?? [];

        return array_values(array_unique(array_merge($ids, $planning)));
    }

    /**
     * @param array<string, TestStatus> $statuses
     * @param list<string> $planningErrors
     * @param list<string> $plannedIds
     */
    public function update(
        array $statuses,
        bool $allowRisky,
        array $planningErrors = [],
        array $plannedIds = [],
    ): void {
        $this->load();
        $failed = array_fill_keys($this->ids ?? [], true);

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

        $planning = array_fill_keys($this->planningIds ?? [], true);

        foreach ($plannedIds as $id) {
            unset($planning[$id]);
        }

        foreach ($planningErrors as $id) {
            $planning[$id] = true;
        }

        $this->ids = array_keys($failed);
        sort($this->ids);
        $this->planningIds = array_keys($planning);
        sort($this->planningIds);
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

        return $this->prune(static function (string $id) use ($root): bool {
            $file = explode('::', $id, 2)[0];

            return is_file($root . '/' . $file);
        });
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

        return $this->prune(static function (string $id) use ($files, $baseIds): bool {
            $file = explode('::', $id, 2)[0];

            if (!isset($files[$file])) {
                return true;
            }

            foreach ($baseIds as $baseId) {
                if ($id === $baseId || str_starts_with($id, $baseId . '::')) {
                    return true;
                }
            }

            return false;
        });
    }

    private function load(): void
    {
        if ($this->ids !== null) {
            return;
        }

        $this->ids = [];
        $this->planningIds = [];

        if (!is_file($this->path)) {
            return;
        }

        $decoded = json_decode((string) file_get_contents($this->path), true);

        if (!is_array($decoded) || !is_array($decoded['failed'] ?? null)) {
            $this->warning = 'Ignoring invalid failure history: ' . $this->path;

            return;
        }

        $this->ids = $this->stringList($decoded['failed']);
        $this->planningIds = $this->stringList($decoded['planning'] ?? null);
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param callable(string): bool $keep
     * @return list<string>
     */
    private function prune(callable $keep): array
    {
        $this->load();
        $failed = [];
        $planning = [];
        $removed = [];

        foreach ($this->ids ?? [] as $id) {
            if ($keep($id)) {
                $failed[] = $id;
            } else {
                $removed[] = $id;
            }
        }

        foreach ($this->planningIds ?? [] as $id) {
            if ($keep($id)) {
                $planning[] = $id;
            } else {
                $removed[] = $id;
            }
        }

        if ($removed !== []) {
            $this->ids = $failed;
            $this->planningIds = $planning;
            $this->write();
        }

        return array_values(array_unique($removed));
    }

    private function write(): void
    {
        $directory = dirname($this->path);

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        $ids = $this->ids ?? [];
        $planning = $this->planningIds ?? [];
        sort($ids);
        sort($planning);

        file_put_contents(
            $this->path,
            json_encode(
                ['version' => 1, 'failed' => $ids, 'planning' => $planning],
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ) . "\n",
        );
    }
}
