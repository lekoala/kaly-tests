<?php

declare(strict_types=1);

namespace Kaly\Tests\Experiments\ExpensiveValidation;

use RuntimeException;

use function array_key_exists;
use function hash;
use function in_array;
use function file_get_contents;
use function is_array;
use function json_decode;

use const JSON_THROW_ON_ERROR;
use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;

/**
 * Logic-only experiment for project-defined development compatibility.
 *
 * This does not simulate expensive execution and does not claim cross-platform
 * behavioral evidence. It exercises the minimum decision contract required by
 * the revised architecture: input identity, successful complete scope, local
 * persistent storage, explicit compatibility policy, provenance and epochs.
 */
final class CompatibilityExperiment
{
    /** @return array<string, mixed> */
    public function run(string $workspace): array
    {
        Spike::ensureDir($workspace);
        $storePath = $workspace . '/validation-store.json';
        $phpMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $policy = [
            'epoch' => 'development-epoch-1',
            'php' => $phpMinor,
            'platforms' => ['linux', 'macos', 'wsl', 'docker'],
            'serviceContracts' => ['postgresql' => '16.x'],
            'policyVersion' => 1,
        ];
        $environment = [
            'platform' => 'linux',
            'php' => $phpMinor,
            'serviceContracts' => ['postgresql' => '16.x'],
        ];
        $input = [
            'boundary' => 'application-search-corpus',
            'inputDigest' => hash('sha256', 'representative-input-not-executed-here'),
            'validationRecipe' => 'relational-invariants:v1',
            'applicationConfiguration' => 'development-config:v1',
        ];
        $validationKey = Spike::stableHash($input);
        $record = [
            'schema' => 'project-development-validation-record:1',
            'validationKey' => $validationKey,
            'status' => 'passed',
            'complete' => true,
            'declaredScope' => 'application-search-corpus',
            'compatibilityPolicyHash' => Spike::stableHash($policy),
            'epoch' => $policy['epoch'],
            'origin' => [
                'environment' => $environment,
                'executedAt' => '2026-12-05T00:00:00Z',
                'freshExecution' => true,
            ],
        ];

        [$unused, $writeMs] = Spike::measure(function () use ($storePath, $validationKey, $record): void {
            for ($iteration = 0; $iteration < 20; $iteration++) {
                $this->putRecord($storePath, $validationKey, $record);
            }
        });
        unset($unused);
        [$lookup, $lookupMs] = Spike::measure(function () use ($storePath, $validationKey): int {
            $hits = 0;

            for ($iteration = 0; $iteration < 20; $iteration++) {
                $hits += $this->getRecord($storePath, $validationKey) === null ? 0 : 1;
            }

            return $hits;
        });

        if ($lookup !== 20) {
            throw new RuntimeException('The local validation store did not return the recorded validation.');
        }

        $scenarios = [
            'same-project-environment' => [
                'expected' => true,
                'record' => $record,
                'environment' => $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'project-approved-alternate-platform' => [
                'expected' => true,
                'record' => $record,
                'environment' => ['platform' => 'docker'] + $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'unlisted-platform' => [
                'expected' => false,
                'record' => $record,
                'environment' => ['platform' => 'freebsd'] + $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'php-runtime-upgrade' => [
                'expected' => false,
                'record' => $record,
                'environment' => ['php' => '9.0'] + $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'service-contract-mismatch' => [
                'expected' => false,
                'record' => $record,
                'environment' => ['serviceContracts' => ['postgresql' => '17.x']] + $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'epoch-change' => [
                'expected' => false,
                'record' => $record,
                'environment' => $environment,
                'policy' => ['epoch' => 'development-epoch-2'] + $policy,
                'input' => $input,
            ],
            'input-change' => [
                'expected' => false,
                'record' => $record,
                'environment' => $environment,
                'policy' => $policy,
                'input' => ['inputDigest' => hash('sha256', 'changed-input')] + $input,
            ],
            'previous-failure' => [
                'expected' => false,
                'record' => ['status' => 'failed'] + $record,
                'environment' => $environment,
                'policy' => $policy,
                'input' => $input,
            ],
            'incomplete-run' => [
                'expected' => false,
                'record' => ['complete' => false] + $record,
                'environment' => $environment,
                'policy' => $policy,
                'input' => $input,
            ],
        ];
        $results = [];
        $allCorrect = true;

        foreach ($scenarios as $name => $scenario) {
            $accepted = $this->accepts(
                $scenario['record'],
                $scenario['input'],
                $scenario['environment'],
                $scenario['policy'],
            );
            $correct = $accepted === $scenario['expected'];
            $allCorrect = $allCorrect && $correct;
            $results[$name] = [
                'accepted' => $accepted,
                'expected' => $scenario['expected'],
                'decisionCorrect' => $correct,
            ];
        }

        return [
            'workload' => 'project compatibility policy',
            'modelOnly' => true,
            'purpose' => 'exercise the minimum development-evidence decision contract without simulating expensive execution',
            'localStore' => [
                'write20Ms' => $writeMs,
                'lookup20Ms' => $lookupMs,
                'hitCount' => $lookup,
            ],
            'policy' => $policy,
            'provenanceSeparatedFromCompatibility' => array_key_exists('platform', $record['origin']['environment'])
                && !array_key_exists('epoch', $record['origin']['environment'])
                && array_key_exists('epoch', $policy),
            'scenarios' => $results,
            'allDecisionsCorrect' => $allCorrect,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $input
     * @param array<string, mixed> $environment
     * @param array<string, mixed> $policy
     */
    private function accepts(array $record, array $input, array $environment, array $policy): bool
    {
        if (($record['status'] ?? null) !== 'passed' || ($record['complete'] ?? false) !== true) {
            return false;
        }

        if (($record['validationKey'] ?? null) !== Spike::stableHash($input)) {
            return false;
        }

        if (($record['compatibilityPolicyHash'] ?? null) !== Spike::stableHash($policy)) {
            return false;
        }

        if (($record['epoch'] ?? null) !== ($policy['epoch'] ?? null)) {
            return false;
        }

        if (($environment['php'] ?? null) !== ($policy['php'] ?? null)) {
            return false;
        }

        if (!in_array($environment['platform'] ?? null, $policy['platforms'] ?? [], true)) {
            return false;
        }

        return ($environment['serviceContracts'] ?? null) === ($policy['serviceContracts'] ?? null);
    }

    /** @param array<string, mixed> $record */
    private function putRecord(string $path, string $validationKey, array $record): void
    {
        $records = $this->readRecords($path);
        $records[$validationKey] = $record;
        Spike::writeJson($path, $records);
    }

    /** @return array<string, mixed>|null */
    private function getRecord(string $path, string $validationKey): ?array
    {
        $records = $this->readRecords($path);
        $record = $records[$validationKey] ?? null;

        return is_array($record) ? $record : null;
    }

    /** @return array<string, mixed> */
    private function readRecords(string $path): array
    {
        $contents = @file_get_contents($path);

        if ($contents === false || $contents === '') {
            return [];
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
