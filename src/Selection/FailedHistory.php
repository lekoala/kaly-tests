<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Filesystem\AtomicFileWriter;
use RuntimeException;

use function array_fill_keys;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function flock;
use function fopen;
use function gmdate;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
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
use const LOCK_EX;
use const LOCK_SH;
use const LOCK_UN;

/**
 * Minimal failure history for --changed.
 *
 * It never stores successes and never skips a test. It remembers test ids that
 * failed (or stayed risky), separately remembers tests whose planning failed,
 * and keeps a global "incomplete" marker. The marker is set when a run could
 * not prove what it executed (a worker lifecycle error or a missing result),
 * and is cleared only by a complete, successful, unrestricted run.
 *
 * The file is read and rewritten under a separate lock file, and replaced with
 * a temporary file plus rename, so concurrent supervisors do not lose entries
 * or produce a torn file. The marker carries a generation: a run captures it at
 * start and cannot clear a marker written by a newer run.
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

    private int $generation = 0;

    /** @var array{runId: string, reasons: list<string>, at: string}|null */
    private ?array $marker = null;

    private ?int $baseGeneration = null;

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
     * Captures the marker generation at the start of the run.
     *
     * A later update may only clear a marker whose generation is unchanged.
     */
    public function snapshot(): void
    {
        $this->load();
        $this->baseGeneration = $this->generation;
    }

    /** @return array{runId: string, reasons: list<string>, at: string}|null */
    public function marker(): ?array
    {
        $this->load();

        return $this->marker;
    }

    /**
     * @param array<string, TestStatus> $statuses
     * @param list<string> $planningErrors
     * @param list<string> $plannedIds
     */
    public function update(
        array $statuses,
        bool $allowRisky,
        array $planningErrors,
        array $plannedIds,
        RunOutcome $outcome,
    ): void {
        $lock = $this->acquireLock(true);

        if ($lock === null) {
            throw new RuntimeException('Cannot lock the failure history: ' . $this->path);
        }

        try {
            $state = $this->readState();
            $unreadable = $this->warning !== null;
            $invalidDocument = $unreadable && str_starts_with($this->warning ?? '', 'Invalid failure history');
            $mayRebuild = $invalidDocument
                && $outcome->mayClear
                && $outcome->incompleteReasons === []
                && !in_array(TestStatus::Skipped, $statuses, true);

            if ($unreadable && !$mayRebuild) {
                return;
            }

            $failed = array_fill_keys($state['failed'], true);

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

            $planning = array_fill_keys($state['planning'], true);

            foreach ($plannedIds as $id) {
                unset($planning[$id]);
            }

            foreach ($planningErrors as $id) {
                $planning[$id] = true;
            }

            $state['failed'] = array_keys($failed);
            $state['planning'] = array_keys($planning);
            $this->applyOutcome($state, $outcome);
            $state = $this->normalizeState($state);
            $this->writeState($state);
            $this->applyState($state);

            if ($mayRebuild) {
                $this->warning = 'Invalid failure history rebuilt after a complete unrestricted validation: ' . $this->path;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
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

        $lock = $this->acquireLock(false);

        if ($lock === null) {
            return;
        }

        try {
            $this->applyState($this->readState());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * } $state
     */
    private function applyOutcome(array &$state, RunOutcome $outcome): void
    {
        $reasons = array_values(array_unique($outcome->incompleteReasons));

        if ($reasons !== []) {
            $state['marker'] = [
                'runId' => $outcome->runId,
                'reasons' => $reasons,
                'at' => gmdate('c'),
            ];
            $state['generation']++;

            return;
        }

        if (!$outcome->mayClear || $state['marker'] === null) {
            return;
        }

        if ($this->baseGeneration === null || $state['generation'] !== $this->baseGeneration) {
            return;
        }

        $state['marker'] = null;
        $state['generation']++;
    }

    /**
     * @param array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * } $state
     * @return array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * }
     */
    private function normalizeState(array $state): array
    {
        $state['failed'] = array_values(array_unique($state['failed']));
        sort($state['failed']);
        $state['planning'] = array_values(array_unique($state['planning']));
        sort($state['planning']);

        return $state;
    }

    /**
     * @return array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * }
     */
    private function readState(): array
    {
        $this->warning = null;

        $state = [
            'generation' => 0,
            'marker' => null,
            'failed' => [],
            'planning' => [],
        ];

        if (!is_file($this->path)) {
            return $state;
        }

        $contents = file_get_contents($this->path);

        if ($contents === false) {
            $this->warning = 'Cannot read failure history: ' . $this->path;

            return $state;
        }

        $decoded = json_decode($contents, true);

        if (!is_array($decoded) || !is_array($decoded['failed'] ?? null)) {
            $this->warning = 'Invalid failure history: ' . $this->path;

            return $state;
        }

        $version = $decoded['version'] ?? 1;
        $planning = $decoded['planning'] ?? [];
        $generation = $decoded['generation'] ?? 0;
        $marker = $decoded['marker'] ?? null;
        $valid = ($version === 1 || $version === 2)
            && is_array($planning)
            && is_int($generation)
            && ($marker === null || $this->markerFrom($marker) !== null);

        foreach ([$decoded['failed'], $planning] as $list) {
            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $id) {
                if (!is_string($id)) {
                    $valid = false;
                }
            }
        }

        if (!$valid) {
            $this->warning = 'Invalid failure history: ' . $this->path;

            return $state;
        }

        $state['failed'] = $this->stringList($decoded['failed']);
        $state['planning'] = $this->stringList($planning);
        $state['generation'] = is_int($generation) ? $generation : 0;
        $state['marker'] = $this->markerFrom($marker);

        return $state;
    }

    /**
     * @param array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * } $state
     */
    private function writeState(array $state): void
    {
        $document = [
            'version' => 2,
            'generation' => $state['generation'],
            'marker' => $state['marker'],
            'failed' => $state['failed'],
            'planning' => $state['planning'],
        ];

        $contents = json_encode(
            $document,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ) . "\n";

        AtomicFileWriter::write($this->path, $contents, 'failure history');
    }

    /**
     * @param array{
     *   generation: int,
     *   marker: array{runId: string, reasons: list<string>, at: string}|null,
     *   failed: list<string>,
     *   planning: list<string>
     * } $state
     */
    private function applyState(array $state): void
    {
        $this->ids = $state['failed'];
        $this->planningIds = $state['planning'];
        $this->generation = $state['generation'];
        $this->marker = $state['marker'];
    }

    /**
     * @param callable(string): bool $keep
     * @return list<string>
     */
    private function prune(callable $keep): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $lock = $this->acquireLock(true);

        if ($lock === null) {
            return [];
        }

        $removed = [];

        try {
            $state = $this->readState();
            $failed = [];
            $planning = [];

            foreach ($state['failed'] as $id) {
                if ($keep($id)) {
                    $failed[] = $id;
                } else {
                    $removed[] = $id;
                }
            }

            foreach ($state['planning'] as $id) {
                if ($keep($id)) {
                    $planning[] = $id;
                } else {
                    $removed[] = $id;
                }
            }

            $state['failed'] = $failed;
            $state['planning'] = $planning;
            $state = $this->normalizeState($state);

            if ($removed !== []) {
                $this->writeState($state);
            }

            $this->applyState($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return array_values(array_unique($removed));
    }

    /**
     * @return resource|null
     */
    private function acquireLock(bool $write): mixed
    {
        $directory = dirname($this->path);

        if ($write && !is_dir($directory)) {
            if (!mkdir($directory, 0o777, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the failure history directory: ' . $directory);
            }
        }

        if (!is_dir($directory)) {
            return null;
        }

        $handle = fopen($this->path . '.lock', 'c');

        if ($handle === false) {
            throw new RuntimeException('Cannot open the failure history lock: ' . $this->path . '.lock');
        }

        if (!flock($handle, $write ? LOCK_EX : LOCK_SH)) {
            fclose($handle);

            throw new RuntimeException('Cannot lock the failure history: ' . $this->path);
        }

        return $handle;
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
     * @return array{runId: string, reasons: list<string>, at: string}|null
     */
    private function markerFrom(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $runId = $value['runId'] ?? null;
        $at = $value['at'] ?? null;
        $reasons = $value['reasons'] ?? null;

        if (!is_string($runId) || !is_string($at) || !is_array($reasons)) {
            return null;
        }

        $list = [];

        foreach ($reasons as $reason) {
            if (is_string($reason) && $reason !== '') {
                $list[] = $reason;
            }
        }

        if ($list === []) {
            return null;
        }

        return [
            'runId' => $runId,
            'reasons' => array_values(array_unique($list)),
            'at' => $at,
        ];
    }
}
