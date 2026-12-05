<?php

declare(strict_types=1);

use Kaly\Tests\Experiments\ExpensiveValidation\CompatibilityExperiment;
use Kaly\Tests\Experiments\ExpensiveValidation\CorpusExperiment;
use Kaly\Tests\Experiments\ExpensiveValidation\PostgresExperiment;
use Kaly\Tests\Experiments\ExpensiveValidation\Spike;

require_once __DIR__ . '/src/Spike.php';
require_once __DIR__ . '/src/CompatibilityExperiment.php';
require_once __DIR__ . '/src/CorpusExperiment.php';
require_once __DIR__ . '/src/PostgresExperiment.php';

$root = dirname(__DIR__, 2);
$workspace = $root . '/.temp/expensive-validation';
Spike::ensureDir($workspace);
$lockPath = $root . '/.temp/expensive-validation.lock';
$lock = fopen($lockPath, 'c+');

if ($lock === false || !flock($lock, LOCK_EX)) {
    fwrite(STDERR, "Cannot lock the expensive-validation workspace.
");
    exit(2);
}

$mode = $argv[1] ?? 'all';
$repeat = 3;
$quick = in_array('--quick', $argv, true);

if ($quick) {
    $repeat = 1;
}

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--repeat=')) {
        $repeat = max(1, (int) substr($argument, 9));
    }
}

$startedAt = hrtime(true);
$results = [
    'schema' => 'expensive-validation-spike-results:1',
    'generatedAt' => gmdate('c'),
    'mode' => $mode,
    'quick' => $quick,
    'php' => PHP_VERSION,
    'workloads' => [],
];

if ($mode === 'compatibility' || $mode === 'all') {
    $results['workloads']['compatibility'] = (new CompatibilityExperiment())->run($workspace . '/compatibility-lab');
}

if ($mode === 'corpus' || $mode === 'all') {
    $results['workloads']['corpus'] = (new CorpusExperiment())->run($workspace . '/corpus-lab', [
        'repeat' => $repeat,
        'files' => $quick ? 160 : 1_200,
        'rows' => $quick ? 120 : 180,
        'rounds' => 24,
    ]);
}

if ($mode === 'postgres' || $mode === 'all') {
    $results['workloads']['postgres'] = (new PostgresExperiment())->run($workspace . '/postgres-lab', [
        'repeat' => $repeat,
        'authors' => 240,
        'documents' => $quick ? 8000 : 24000,
    ]);
}

$results['durationMs'] = (hrtime(true) - $startedAt) / 1_000_000;
$output = $workspace . '/results-latest.json';
Spike::writeJson($output, $results);
fwrite(STDOUT, "wrote {$output}\n" . json_encode([
    'durationMs' => $results['durationMs'],
    'compatibility' => $results['workloads']['compatibility']['allDecisionsCorrect'] ?? null,
    'corpus' => $results['workloads']['corpus']['economics'] ?? null,
    'postgres' => $results['workloads']['postgres']['economics'] ?? null,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
flock($lock, LOCK_UN);
fclose($lock);
