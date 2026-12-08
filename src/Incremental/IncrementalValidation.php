<?php

declare(strict_types=1);

namespace Kaly\Tests\Incremental;

use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Selection\Change;
use Kaly\Tests\Selection\ChangedSelector;
use RuntimeException;

/** @internal */
final class IncrementalValidation
{
    /** @var resource|null */
    private $lock = null;

    private readonly string $root;

    /** @var list<string> */
    private readonly array $snapshotExclusions;

    /** @var array<array-key, callable> */
    private array $serviceProbes = [];

    /** @param list<string> $snapshotExclusions */
    public function __construct(
        string $root,
        private readonly string $storePath,
        array $snapshotExclusions = [],
    ) {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->snapshotExclusions = $snapshotExclusions;
    }

    /**
     * @param array<array-key, string>|null $snapshot Pre-captured workspace baseline.
     * @return array{path: string, store: array<string, mixed>, snapshot: array<array-key, string>, environment: array<string, mixed>, compatibility: array<string, mixed>, environmentSatisfied: bool}
     */
    public function begin(array $compatibility, ?array $snapshot = null): array
    {
        $this->acquireLock();
        $environment = [
            'platform' => PHP_OS_FAMILY,
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'phpVersion' => PHP_VERSION,
        ];
        $compatibility['php'] ??= $environment['php'];
        $compatibility['epoch'] ??= 'default';
        $compatibility['services'] ??= [];
        $probes = is_array($compatibility['serviceProbes'] ?? null) ? $compatibility['serviceProbes'] : [];
        unset($compatibility['serviceProbes']);

        $observedServices = [];
        $this->serviceProbes = [];
        $environmentSatisfied = $environment['php'] === $compatibility['php'];

        $requiredServices = is_array($compatibility['services']) ? $compatibility['services'] : [];
        $compatibility['services'] = $requiredServices;

        foreach ($requiredServices as $service => $required) {
            $probe = $probes[$service] ?? null;

            if (is_callable($probe)) {
                $this->serviceProbes[$service] = $probe;
            }

            $observed = is_callable($probe) ? (string) $probe() : getenv('KALY_TEST_SERVICE_' . strtoupper((string) $service));
            $observed = is_string($observed) ? trim($observed) : null;
            $observedServices[$service] = $observed;

            if ($observed === null || $observed !== (string) $required) {
                $environmentSatisfied = false;
            }
        }
        $environment['services'] = $observedServices;

        /** @var array<string, mixed> $compatibilityDocument */
        $compatibilityDocument = $compatibility;
        /** @var array<string, mixed> $environmentDocument */
        $environmentDocument = $environment;

        return [
            'environmentSatisfied' => $environmentSatisfied,
            'path' => $this->storePath,
            'store' => $this->read(),
            'snapshot' => $snapshot ?? ProjectSnapshot::read($this->root, $this->snapshotExclusions),
            'environment' => $environmentDocument,
            'compatibility' => $compatibilityDocument,
        ];
    }

    /**
     * @param array{path: string, store: array<string, mixed>, snapshot: array<array-key, string>, environment: array<string, mixed>, compatibility: array<string, mixed>, environmentSatisfied: bool} $state
     * @param list<string> $scopeFiles
     * @param array<string, list<string>> $expectedCasesByFile
     * @param list<string> $previousFailures
     * @return array{affected: list<string>, reusable: list<string>, records: array<string, array<string, mixed>>, changes: list<string>, compatible: bool}
     */
    public function decide(array $state, ChangedSelector $selector, array $scopeFiles, array $expectedCasesByFile, array $previousFailures = [], bool $incomplete = false): array
    {
        $store = $state['store'];
        if (($state['environmentSatisfied'] ?? false) !== true) {
            $records = $this->normalizeScopes($store['scopes'] ?? null);
            foreach ($scopeFiles as $file) {
                unset($records[$file]);
            }
            $store['scopes'] = $records;
            $this->write($store);

            return [
                'affected' => $scopeFiles,
                'reusable' => [],
                'records' => [],
                'changes' => [],
                'compatible' => false,
            ];
        }

        $compatible = ($store['compatibility'] ?? null) === $state['compatibility'];
        /** @var array<array-key, string> $snapshotBefore */
        $snapshotBefore = [];
        if (is_array($store['snapshot'] ?? null)) {
            foreach ($store['snapshot'] as $path => $digest) {
                if ((is_string($path) || is_int($path)) && is_string($digest)) {
                    $snapshotBefore[(string) $path] = $digest;
                }
            }
        }
        $diff = $compatible ? ProjectSnapshot::diff($snapshotBefore, $state['snapshot']) : [];
        $changes = [];

        foreach ($diff as $change) {
            $changes[] = new Change($change['path'], $change['status']);
        }

        $selection = $compatible && ($changes !== [] || $previousFailures !== []) && !$incomplete
            ? $selector->select($changes, $previousFailures, $this->root)
            : null;

        $affected = [];
        if (!$compatible || $snapshotBefore === [] || $incomplete) {
            $affected = $scopeFiles;
        } elseif ($selection !== null) {
            $affected = $selection->fullRun ? $scopeFiles : $selection->files();
        }

        $records = $this->normalizeScopes($store['scopes'] ?? null);
        $records = array_intersect_key($records, array_fill_keys($scopeFiles, true));
        $affected = array_values(array_unique(array_intersect($affected, $scopeFiles)));

        foreach ($scopeFiles as $file) {
            if (!$this->usableRecord($records[$file] ?? null, $expectedCasesByFile[$file] ?? []) && !in_array($file, $affected, true)) {
                $affected[] = $file;
            }
        }
        sort($affected);

        $reusable = [];
        foreach ($scopeFiles as $file) {
            if (!in_array($file, $affected, true) && $this->usableRecord($records[$file] ?? null, $expectedCasesByFile[$file] ?? [])) {
                $reusable[] = $file;
            }
        }

        // Invalidate attempted scopes before execution. A killed supervisor
        // therefore cannot leave their previous successes incorrectly reusable.
        foreach ($affected as $file) {
            unset($records[$file]);
        }
        $store['compatibility'] = $state['compatibility'];
        $store['snapshot'] = $compatible ? $snapshotBefore : [];
        $store['scopes'] = $records;
        $this->write($store);

        return [
            'affected' => $affected,
            'reusable' => $reusable,
            'records' => $records,
            'changes' => array_map(static fn (Change $change): string => $change->describe(), $changes),
            'compatible' => $compatible,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $records
     * @param list<string> $reusable
     * @return list<TestResult>
     */
    public function reusedResults(array $records, array $reusable): array
    {
        $results = [];

        foreach ($reusable as $file) {
            $record = $records[$file] ?? null;
            if (!$this->usableRecord($record)) {
                continue;
            }

            if (!is_array($record['cases'])) {
                continue;
            }

            foreach ($record['cases'] as $case) {
                if (!is_array($case) || !is_string($case['id'] ?? null)) {
                    continue;
                }

                $results[] = new TestResult(
                    $case['id'],
                    TestStatus::Passed,
                    assertions: 0,
                    evidenceReused: true,
                    evidenceAssertions: (int) ($case['assertions'] ?? 0),
                    evidenceAvoidedMs: (float) ($case['durationMs'] ?? 0.0),
                    evidenceSource: 'incremental-state',
                    evidenceProducer: is_array($record['origin'] ?? null) && is_string($record['origin']['runId'] ?? null) ? $record['origin']['runId'] : 'unknown',
                );
            }
        }

        return $results;
    }

    /**
     * @param array{path: string, store: array<string, mixed>, snapshot: array<array-key, string>, environment: array<string, mixed>, compatibility: array<string, mixed>, environmentSatisfied: bool} $state
     * @param array{affected: list<string>, reusable: list<string>, records: array<string, array<string, mixed>>, changes: list<string>, compatible: bool} $decision
     * @param list<TestResult> $executed
     * @param list<string> $expectedIds
     * @param array<string, mixed> $environment
     */
    public function publish(array $state, array $decision, array $executed, array $expectedIds, array $environment): bool
    {
        if (!$this->serviceInputsUnchanged($state)
            || ProjectSnapshot::diff($state['snapshot'], ProjectSnapshot::read($this->root, $this->snapshotExclusions)) !== []) {
            $this->invalidateAll($state['compatibility']);

            return false;
        }

        $store = $this->read();
        $scopes = $this->normalizeScopes($store['scopes'] ?? null);
        $byFile = [];
        $expectedByFile = [];

        foreach ($executed as $result) {
            $file = explode('::', $result->id, 2)[0];
            $byFile[$file][$result->id] = $result;
        }
        foreach ($expectedIds as $id) {
            $file = explode('::', $id, 2)[0];
            $expectedByFile[$file][$id] = true;
        }

        foreach ($decision['affected'] as $file) {
            if (!is_string($file)) {
                continue;
            }
            $cases = $byFile[$file] ?? [];
            $expected = $expectedByFile[$file] ?? [];
            if ($cases === [] || $expected === []) {
                continue;
            }

            $complete = count($cases) === count($expected);
            foreach (array_keys($expected) as $id) {
                if (!isset($cases[$id])) {
                    $complete = false;
                    break;
                }
            }
            $caseDocuments = [];
            foreach ($cases as $case) {
                if ($case->status !== TestStatus::Passed) {
                    $complete = false;
                    break;
                }
                $caseDocuments[] = [
                    'id' => $case->id,
                    'assertions' => $case->assertions,
                    'durationMs' => $case->durationMs,
                ];
            }

            if (!$complete) {
                continue;
            }

            $scopes[$file] = [
                'status' => 'passed',
                'complete' => true,
                'cases' => $caseDocuments,
                'origin' => [
                    'runId' => $environment['runId'] ?? 'unknown',
                    'executedAt' => gmdate('c'),
                    'environment' => $environment,
                ],
            ];
        }

        $this->write([
            'schema' => 'kaly-tests-incremental:1',
            'compatibility' => $state['compatibility'],
            'snapshot' => $state['snapshot'],
            'scopes' => $scopes,
        ]);

        return true;
    }

    /** @param array{path: string, store: array<string, mixed>, snapshot: array<array-key, string>, environment: array<string, mixed>, compatibility: array<string, mixed>, environmentSatisfied: bool} $state */
    private function serviceInputsUnchanged(array $state): bool
    {
        $requiredServices = is_array($state['compatibility']['services'] ?? null) ? $state['compatibility']['services'] : [];
        $observedBefore = is_array($state['environment']['services'] ?? null) ? $state['environment']['services'] : [];

        foreach ($requiredServices as $service => $_required) {
            $probe = $this->serviceProbes[$service] ?? null;

            try {
                $observed = is_callable($probe) ? (string) $probe() : getenv('KALY_TEST_SERVICE_' . strtoupper((string) $service));
            } catch (\Throwable) {
                return false;
            }

            $observed = is_string($observed) ? trim($observed) : null;

            if (!array_key_exists($service, $observedBefore) || $observedBefore[$service] !== $observed) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $compatibility */
    public function invalidateAll(array $compatibility): void
    {
        $this->write([
            'schema' => 'kaly-tests-incremental:1',
            'compatibility' => $compatibility,
            'snapshot' => [],
            'scopes' => [],
        ]);
    }

    public function finish(): void
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        if (!is_file($this->storePath)) {
            return ['schema' => 'kaly-tests-incremental:1', 'compatibility' => [], 'snapshot' => [], 'scopes' => []];
        }

        $contents = file_get_contents($this->storePath);
        if (!is_string($contents) || $contents === '') {
            return ['schema' => 'kaly-tests-incremental:1', 'compatibility' => [], 'snapshot' => [], 'scopes' => []];
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return ['schema' => 'kaly-tests-incremental:1', 'compatibility' => [], 'snapshot' => [], 'scopes' => []];
        }

        if (!is_array($decoded) || ($decoded['schema'] ?? null) !== 'kaly-tests-incremental:1') {
            return ['schema' => 'kaly-tests-incremental:1', 'compatibility' => [], 'snapshot' => [], 'scopes' => []];
        }

        /** @var array<string, mixed> $normalized */
        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /** @param array<string, mixed> $store */
    private function write(array $store): void
    {
        $directory = dirname($this->storePath);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create incremental validation state directory.');
        }

        $json = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $temporary = $this->storePath . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $this->storePath)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException('Cannot write incremental validation state.');
        }
    }


    /** @return array<string, array<string, mixed>> */
    private function normalizeScopes(mixed $value): array
    {
        $scopes = [];
        if (!is_array($value)) {
            return $scopes;
        }

        foreach ($value as $file => $record) {
            if (is_string($file) && is_array($record)) {
                /** @var array<string, mixed> $normalizedRecord */
                $normalizedRecord = [];
                foreach ($record as $key => $recordValue) {
                    if (is_string($key)) {
                        $normalizedRecord[$key] = $recordValue;
                    }
                }
                $scopes[$file] = $normalizedRecord;
            }
        }

        return $scopes;
    }

    /** @param list<string>|null $expectedIds */
    private function usableRecord(mixed $record, ?array $expectedIds = null): bool
    {
        if (!is_array($record)
            || ($record['status'] ?? null) !== 'passed'
            || ($record['complete'] ?? false) !== true
            || !is_array($record['cases'] ?? null)) {
            return false;
        }

        if ($expectedIds === null) {
            return true;
        }

        $recordedIds = [];
        foreach ($record['cases'] as $case) {
            if (!is_array($case) || !is_string($case['id'] ?? null)) {
                return false;
            }
            $recordedIds[] = $case['id'];
        }
        sort($recordedIds);
        $expected = $expectedIds;
        sort($expected);

        return $recordedIds === $expected;
    }

    private function acquireLock(): void
    {
        $directory = dirname($this->storePath);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create incremental validation state directory.');
        }

        $lock = fopen($this->storePath . '.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock incremental validation state.');
        }
        $this->lock = $lock;
    }
}
