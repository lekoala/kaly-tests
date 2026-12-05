<?php

declare(strict_types=1);

namespace Kaly\Tests\Experiments\DevelopmentEvidence;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Experimental project-level development evidence prototype.
 *
 * This is deliberately outside the production runner and public API. It uses
 * the consuming project's own selection configuration as the conservative
 * impact boundary, keeps a local JSON store and never reports reused work as
 * fresh execution.
 */
final class DevelopmentEvidence
{
    private const EXCLUDED_DIRECTORIES = ['.git', '.kaly-tests', '.temp', 'vendor', 'node_modules'];

    /** @return array<string, mixed> */
    public function run(string $project, ?string $storePath = null, bool $force = false, string $epoch = 'development-epoch-1', ?int $timeoutSeconds = null): array
    {
        $project = rtrim($project, '/');
        require_once $project . '/vendor/autoload.php';
        if (is_file($project . '/tests/bootstrap.php')) {
            require_once $project . '/tests/bootstrap.php';
        }
        $storePath ??= $project . '/.kaly-tests/development-evidence.json';
        $this->ensureDirectory(dirname($storePath));
        $contractFile = $project . '/tests/development-evidence.php';
        $contract = is_file($contractFile) ? require $contractFile : [];
        if (!is_array($contract)) {
            throw new RuntimeException('tests/development-evidence.php must return a compatibility contract array.');
        }
        $environment = $this->environment();
        $policy = [
            'php' => $contract['php'] ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'serviceContracts' => $contract['serviceContracts'] ?? [],
            'epoch' => $epoch,
            'policyVersion' => $contract['policyVersion'] ?? 1,
        ];

        [$snapshot, $scanMs] = $this->measure(fn (): array => $this->snapshot($project));
        $inventory = $this->testInventory($project);
        $store = $this->readStore($storePath);
        $storeCompatible = $this->storeCompatible($store, $policy, $environment);
        $baseline = is_array($store['snapshot'] ?? null) ? $store['snapshot'] : [];
        [$changes, $diffMs] = $this->measure(fn (): array => $this->changes($baseline, $snapshot));

        [$affected, $selectionMs] = $this->measure(function () use ($project, $changes, $inventory, $force, $storeCompatible): array {
            if ($force || !$storeCompatible) {
                return ['files' => $inventory, 'fullRun' => true, 'reasons' => [], 'changes' => []];
            }

            if ($changes === []) {
                return ['files' => [], 'fullRun' => false, 'reasons' => [], 'changes' => []];
            }

            $selection = $this->select($project, $changes);

            return [
                'files' => $selection->fullRun ? $inventory : $selection->files(),
                'fullRun' => $selection->fullRun,
                'reasons' => $selection->reasons,
                'changes' => array_map(static fn ($change): string => $change->describe(), $changes),
            ];
        });

        $records = is_array($store['scopes'] ?? null) ? $store['scopes'] : [];
        foreach (array_keys($records) as $scope) {
            if (!in_array($scope, $inventory, true)) {
                unset($records[$scope]);
            }
        }

        $affectedFiles = array_values(array_unique($affected['files']));
        foreach ($inventory as $file) {
            if (!isset($records[$file]) || !is_array($records[$file]) || !$this->recordUsable($records[$file], $policy)) {
                if (!in_array($file, $affectedFiles, true)) {
                    $affectedFiles[] = $file;
                }
            }
        }
        sort($affectedFiles);

        $reusedFiles = [];
        if (!$force && $storeCompatible) {
            foreach ($inventory as $file) {
                if (!in_array($file, $affectedFiles, true) && isset($records[$file]) && is_array($records[$file]) && $this->recordUsable($records[$file], $policy)) {
                    $reusedFiles[] = $file;
                }
            }
        }

        [$execution, $executionMs] = $this->measure(fn (): array => $this->execute($project, $affectedFiles, $inventory, $timeoutSeconds));
        $report = $execution['report'];
        $complete = $execution['complete'];
        $executedFiles = $execution['files'];
        $succeeded = $complete && $execution['exitCode'] === 0 && $this->reportPassed($report, $affectedFiles);
        $carried = [];

        if ($succeeded) {
            foreach ($reusedFiles as $file) {
                $record = $records[$file];
                $record['lastReusedAt'] = gmdate('c');
                $record['reuseCount'] = ($record['reuseCount'] ?? 0) + 1;
                $carried[$file] = $record;
            }

            foreach ($executedFiles as $file) {
                $cases = array_values(array_filter(
                    $report['tests'] ?? [],
                    static fn (array $case): bool => str_starts_with((string) ($case['id'] ?? ''), $file . '::'),
                ));
                if ($cases === []) {
                    continue;
                }

                $carried[$file] = [
                    'scope' => $file,
                    'status' => 'passed',
                    'complete' => true,
                    'caseCount' => count($cases),
                    'assertions' => array_sum(array_map(static fn (array $case): int => (int) ($case['assertions'] ?? 0), $cases)),
                    'durationMs' => array_sum(array_map(static fn (array $case): float => (float) ($case['durationMs'] ?? 0.0), $cases)),
                    'origin' => [
                        'runId' => $report['runId'] ?? 'unknown',
                        'executedAt' => gmdate('c'),
                        'freshExecution' => true,
                        'environment' => $environment,
                    ],
                    'reuseCount' => 0,
                ];
            }

            $store = [
                'schema' => 'development-evidence-prototype:1',
                'policy' => $policy,
                'snapshot' => $snapshot,
                'scopes' => $carried,
            ];
            $this->writeJson($storePath, $store);
        } elseif ($affectedFiles !== []) {
            foreach ($affectedFiles as $file) {
                unset($records[$file]);
            }
            $store = [
                'schema' => 'development-evidence-prototype:1',
                'policy' => is_array($store['policy'] ?? null) ? $store['policy'] : $policy,
                'snapshot' => $baseline,
                'scopes' => $records,
            ];
            $this->writeJson($storePath, $store);
        }

        return [
            'project' => $project,
            'store' => $storePath,
            'policy' => $policy,
            'environment' => $environment,
            'force' => $force,
            'storeCompatible' => $storeCompatible,
            'changedFiles' => $affected['changes'] ?? [],
            'fullRunRequired' => $affected['fullRun'],
            'inventoryFiles' => count($inventory),
            'affectedFiles' => $affectedFiles,
            'reusedFiles' => $reusedFiles,
            'executedFiles' => $executedFiles,
            'executionExitCode' => $execution['exitCode'],
            'executionComplete' => $complete,
            'validationSucceeded' => $succeeded,
            'timings' => [
                'snapshotMs' => $scanMs,
                'diffMs' => $diffMs,
                'selectionMs' => $selectionMs,
                'evidenceVerificationMs' => $scanMs + $diffMs + $selectionMs,
                'executionMs' => $executionMs,
                'runnerTestMs' => $report['totals']['timeMs'] ?? 0.0,
                'acquisitionMs' => $report['phases']['acquisitionMs'] ?? 0.0,
                'testMs' => $report['phases']['testMs'] ?? 0.0,
                'cleanupMs' => $report['phases']['cleanupMs'] ?? 0.0,
            ],
            'runnerTotals' => $report['totals'] ?? null,
            'records' => count($carried),
        ];
    }

    /** @return array{platform: string, php: string, phpVersion: string, serviceContracts: array<string, string>} */
    private function environment(): array
    {
        return [
            'platform' => PHP_OS_FAMILY,
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'phpVersion' => PHP_VERSION,
            'serviceContracts' => $this->serviceContracts(),
        ];
    }

    /** @return array<string, string> */
    private function serviceContracts(): array
    {
        $url = $_ENV['DATABASE_URL'] ?? null;
        if (!is_string($url) || !str_starts_with($url, 'postgresql://')) {
            return [];
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return [];
        }

        try {
            $pdo = new \PDO(
                'pgsql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 5432) . ';dbname=' . trim($parts['path'] ?? '', '/'),
                $parts['user'] ?? null,
                isset($parts['pass']) ? urldecode($parts['pass']) : null,
            );
            $version = (string) $pdo->query('SHOW server_version')->fetchColumn();

            return ['postgresql' => explode('.', $version, 2)[0]];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $store @param array<string, mixed> $policy @param array<string, mixed> $environment */
    private function storeCompatible(array $store, array $policy, array $environment): bool
    {
        $storedPolicy = $store['policy'] ?? null;
        if (!is_array($storedPolicy) || $storedPolicy !== $policy) {
            return false;
        }

        return $environment['php'] === $policy['php']
            && $this->serviceContractsCompatible($environment['serviceContracts'], $policy['serviceContracts']);
    }

    /** @param array<string, string> $observed @param array<string, string> $required */
    private function serviceContractsCompatible(array $observed, array $required): bool
    {
        foreach ($required as $service => $version) {
            if (($observed[$service] ?? null) !== $version) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $record @param array<string, mixed> $policy */
    private function recordUsable(array $record, array $policy): bool
    {
        $originEnvironment = $record['origin']['environment'] ?? null;
        if (!is_array($originEnvironment)) {
            return false;
        }

        // Both sides of reuse must satisfy the project policy. The exact OS,
        // architecture, patch versions and vendor contents are deliberately
        // outside this development-compatibility boundary.
        $producerCompatible = ($originEnvironment['php'] ?? null) === ($policy['php'] ?? null)
            && $this->serviceContractsCompatible($originEnvironment['serviceContracts'] ?? [], $policy['serviceContracts'] ?? []);

        return $producerCompatible
            && ($record['status'] ?? null) === 'passed'
            && ($record['complete'] ?? false) === true;
    }

    /** @return list<string> */
    private function testInventory(string $project): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($project . '/tests'));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, strlen($project) + 1);

            // The prototype composition intentionally excludes the optional
            // Buggregator scenario, matching --without=buggregator below.
            if (str_starts_with($relative, 'tests/Buggregator/')) {
                continue;
            }

            if (str_ends_with($path, '.test.php')) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    /** @return array<string, string> */
    private function snapshot(string $project): array
    {
        $snapshot = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($project, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, strlen($project) + 1);
            $first = explode('/', $relative, 2)[0];
            if (in_array($first, self::EXCLUDED_DIRECTORIES, true)) {
                continue;
            }

            if ($file->isLink()) {
                $snapshot[$relative] = 'link:' . hash('sha256', (string) readlink($path));
            } elseif ($file->isFile()) {
                $snapshot[$relative] = 'file:' . hash_file('sha256', $path);
            }
        }
        ksort($snapshot);

        return $snapshot;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<object>
     */
    private function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $path => $digest) {
            if (!array_key_exists($path, $before)) {
                $changes[] = $this->change($path, 'added');
            } elseif ($before[$path] !== $digest) {
                $changes[] = $this->change($path, 'modified');
            }
        }
        foreach ($before as $path => $digest) {
            if (!array_key_exists($path, $after)) {
                $changes[] = $this->change($path, 'deleted');
            }
        }

        return $changes;
    }

    private function change(string $path, string $status): object
    {
        $class = 'Kaly\\Tests\\Selection\\Change';

        return new $class($path, $status);
    }

    private function select(string $project, array $changes): object
    {
        require_once $project . '/vendor/autoload.php';
        $config = require $project . '/tests/selection.php';
        $class = 'Kaly\\Tests\\Selection\\ChangedSelector';
        $selector = new $class($config);

        return $selector->select($changes, [], $project);
    }

    /**
     * @param list<string> $affectedFiles
     * @param list<string> $inventory
     * @return array{report: array<string, mixed>, complete: bool, exitCode: int, files: list<string>}
     */
    private function execute(string $project, array $affectedFiles, array $inventory, ?int $timeoutSeconds): array
    {
        if ($affectedFiles === []) {
            return ['report' => [], 'complete' => true, 'exitCode' => 0, 'files' => []];
        }

        $json = tempnam(sys_get_temp_dir(), 'kaly-evidence-');
        $stdout = tempnam(sys_get_temp_dir(), 'kaly-evidence-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'kaly-evidence-err-');
        $command = 'cd ' . escapeshellarg($project) . ' && ';
        if ($timeoutSeconds !== null) {
            $command .= 'timeout ' . (int) $timeoutSeconds . ' ';
        }
        $command .= 'php vendor/bin/kaly-tests --bootstrap=tests/bootstrap.php --without=buggregator --json=' . escapeshellarg($json);

        sort($affectedFiles);
        sort($inventory);
        if ($affectedFiles !== $inventory) {
            $patterns = array_map(static fn (string $file): string => preg_quote($file, '~'), $affectedFiles);
            $command .= ' --filter=' . escapeshellarg('~^(?:' . implode('|', $patterns) . ')::~');
        }
        $command .= ' >' . escapeshellarg($stdout) . ' 2>' . escapeshellarg($stderr);
        exec($command, $unused, $exitCode);

        $report = [];
        $contents = is_string($json) ? file_get_contents($json) : false;
        if (is_string($contents) && $contents !== '') {
            $decoded = json_decode($contents, true);
            if (is_array($decoded)) {
                $report = $decoded;
            }
        }

        $files = [];
        foreach ($report['tests'] ?? [] as $case) {
            $id = (string) ($case['id'] ?? '');
            $file = explode('::', $id, 2)[0];
            if ($file !== '') {
                $files[$file] = true;
            }
        }

        return [
            'report' => $report,
            'complete' => $exitCode !== 124 && $report !== [],
            'exitCode' => $exitCode,
            'files' => array_keys($files),
        ];
    }

    /** @param array<string, mixed> $report @param list<string> $affectedFiles */
    private function reportPassed(array $report, array $affectedFiles): bool
    {
        if ($report === []) {
            return $affectedFiles === [];
        }

        $totals = $report['totals'] ?? [];

        return (int) ($totals['failed'] ?? 1) === 0
            && (int) ($totals['error'] ?? 1) === 0
            && (int) ($totals['risky'] ?? 1) === 0
            && (int) ($totals['missing'] ?? 1) === 0
            && ($report['runtimeErrors'] ?? []) === [];
    }

    /** @return array<string, mixed> */
    private function readStore(string $path): array
    {
        $contents = @file_get_contents($path);
        if (!is_string($contents) || $contents === '') {
            return [];
        }
        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $value */
    private function writeJson(string $path, array $value): void
    {
        $temporary = $path . '.tmp';
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
            throw new RuntimeException('Cannot write development evidence store: ' . $path);
        }
    }

    /** @return array{0: mixed, 1: float} */
    private function measure(callable $operation): array
    {
        $started = hrtime(true);
        $result = $operation();

        return [$result, (hrtime(true) - $started) / 1_000_000];
    }

    private function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create directory: ' . $path);
        }
    }
}
