<?php

declare(strict_types=1);

use Kaly\Tests\Experiments\DevelopmentEvidence\DevelopmentEvidence;

require_once __DIR__ . '/src/DevelopmentEvidence.php';

$options = getopt('', ['project:', 'store::', 'epoch::', 'timeout::', 'force', 'output::']);
$project = $options['project'] ?? null;

if (!is_string($project) || !is_dir($project)) {
    fwrite(STDERR, "Usage: php experiments/development-evidence/run.php --project=/path/to/app [--store=file] [--epoch=name] [--timeout=seconds] [--force] [--output=file]\n");
    exit(2);
}

$result = (new DevelopmentEvidence())->run(
    $project,
    isset($options['store']) && is_string($options['store']) ? $options['store'] : null,
    array_key_exists('force', $options),
    isset($options['epoch']) && is_string($options['epoch']) ? $options['epoch'] : 'development-epoch-1',
    isset($options['timeout']) ? max(1, (int) $options['timeout']) : null,
);

$json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if (isset($options['output']) && is_string($options['output'])) {
    file_put_contents($options['output'], $json);
}
fwrite(STDOUT, $json . "\n");
exit($result['validationSucceeded'] ? 0 : 1);
