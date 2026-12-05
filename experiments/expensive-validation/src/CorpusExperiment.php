<?php

declare(strict_types=1);

namespace Kaly\Tests\Experiments\ExpensiveValidation;

use RuntimeException;

use function abs;
use function array_key_exists;
use function array_keys;
use function array_slice;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function fmod;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function is_dir;
use function is_file;
use function is_finite;
use function json_encode;
use function max;
use function preg_match;
use function rmdir;
use function sprintf;
use function str_repeat;
use function trim;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Generated deterministic corpus experiment.
 *
 * The computation is deliberately real CPU and IO work: parse a substantial
 * corpus, normalize every row, mix numeric values and derive stable per-element
 * output digests. No timers or sleeps are used.
 */
final class CorpusExperiment
{
    /** @param array{files?: int, rows?: int, rounds?: int, repeat?: int} $options */
    public function run(string $workspace, array $options = []): array
    {
        $files = $options['files'] ?? 360;
        $rows = $options['rows'] ?? 180;
        $rounds = $options['rounds'] ?? 24;
        $repeat = $options['repeat'] ?? 3;
        $recipe = [
            'validator' => 'deterministic-normalizer',
            'version' => 1,
            'rows' => $rows,
            'rounds' => $rounds,
            'php' => PHP_VERSION,
        ];

        $this->remove($workspace);
        Spike::ensureDir($workspace);
        $corpus = $workspace . '/corpus';

        [$unused, $initialPreparationMs] = Spike::measure(fn (): array => $this->prepare($corpus, $files, $rows));
        unset($unused);

        $validationMs = [];
        $preparedValidationMs = [];
        $evidenceMs = [];
        $verificationMs = [];
        $evidence = null;
        $baselineValidation = null;

        for ($iteration = 0; $iteration < $repeat; $iteration++) {
            $this->remove($corpus);
            [$prepared, $freshPreparation] = Spike::measure(fn (): array => $this->prepare($corpus, $files, $rows));
            unset($prepared);
            [$validation, $freshValidation] = Spike::measure(fn (): array => $this->validate($corpus, $recipe));
            $validationMs[] = $freshPreparation + $freshValidation;
            $preparedValidationMs[] = $freshValidation;

            [$fingerprint, $fingerprintMs] = Spike::measure(fn (): array => Spike::fingerprintFiles(Spike::filesRecursively($corpus), $corpus));
            [$writtenEvidence, $writeMs] = Spike::measure(fn (): array => $this->evidence($recipe, $fingerprint, $validation));
            $evidenceMs[] = $fingerprintMs + $writeMs;
            $evidence = $writtenEvidence;
            $baselineValidation = $validation;

            [$accepted, $verifyMs] = Spike::measure(fn (): bool => $this->accepts($evidence, $recipe, $corpus));
            if (!$accepted) {
                throw new RuntimeException('Baseline corpus evidence must accept its own boundary.');
            }
            $verificationMs[] = $verifyMs;
        }

        if ($evidence === null || $baselineValidation === null) {
            throw new RuntimeException('Corpus baseline was not produced.');
        }

        $scenarios = [];
        $scenarios['unrelated-file'] = $this->scenario(
            'unrelated-file',
            $corpus,
            $recipe,
            $evidence,
            function () use ($workspace): void {
                file_put_contents($workspace . '/unrelated-note.txt', "outside the validation boundary\n");
            },
        );

        $firstElement = array_keys($evidence['elements'])[0] ?? null;
        if ($firstElement === null) {
            throw new RuntimeException('Corpus evidence has no elements.');
        }

        $scenarios['relevant-input-change'] = $this->scenario(
            'relevant-input-change',
            $corpus,
            $recipe,
            $evidence,
            function () use ($corpus, $firstElement): void {
                $path = $corpus . '/' . $firstElement;
                $contents = (string) file_get_contents($path);
                $lines = explode("\n", trim($contents));
                array_pop($lines);
                file_put_contents($path, implode("\n", $lines) . "\n");
            },
        );

        $scenarios['new-corpus-element'] = $this->scenario(
            'new-corpus-element',
            $corpus,
            $recipe,
            $evidence,
            function () use ($corpus, $files, $rows): void {
                file_put_contents($corpus . '/' . sprintf('element-%04d.data', $files), $this->elementContents($files, $rows));
            },
        );

        $changedRecipe = $recipe;
        $changedRecipe['version'] = 2;
        $changedRecipe['rounds'] = $rounds + 1;
        $scenarios['validator-recipe-change'] = $this->scenario(
            'validator-recipe-change',
            $corpus,
            $changedRecipe,
            $evidence,
            static function (): void {},
        );

        $environmentRecipe = $recipe;
        $environmentRecipe['php'] = 'different-runtime';
        $scenarios['environment-change'] = $this->scenario(
            'environment-change',
            $corpus,
            $environmentRecipe,
            $evidence,
            static function (): void {},
        );

        // Regenerate the unchanged baseline corpus before measuring partial execution.
        $this->remove($corpus);
        $this->prepare($corpus, $files, $rows);
        $partialPath = $corpus . '/' . $firstElement;
        $original = (string) file_get_contents($partialPath);
        file_put_contents($partialPath, $original . ";extra-invalid-row\n");
        [$affected, $partialDiscoveryMs] = Spike::measure(function () use ($corpus, $evidence): array {
            $changedFingerprint = Spike::fingerprintFiles(Spike::filesRecursively($corpus), $corpus);
            $changed = [];

            foreach ($changedFingerprint['elements'] as $identity => $digest) {
                if (($evidence['elements'][$identity]['input'] ?? null) !== $digest) {
                    $changed[] = $identity;
                }
            }

            return $changed;
        });

        if ($affected === []) {
            throw new RuntimeException('The partial corpus scenario did not detect its mutation.');
        }

        [$partialValidation, $partialMs] = Spike::measure(
            fn (): array => $this->validate($corpus, $recipe, $affected),
        );
        file_put_contents($partialPath, $original);

        $sampleCount = max(1, (int) ($files * 0.05));
        $sample = array_slice(array_keys($evidence['elements']), 0, $sampleCount);
        [$sampleValidation, $sampleMs] = Spike::measure(fn (): array => $this->validate($corpus, $recipe, $sample));
        $sampleMatches = true;

        foreach ($sample as $identity) {
            $observed = $sampleValidation['elements'][$identity]['output'] ?? null;
            $expected = $evidence['elements'][$identity]['output'] ?? null;

            if ($observed !== $expected) {
                $sampleMatches = false;
            }
        }

        $fullMedian = Spike::median($validationMs);
        $preparedMedian = Spike::median($preparedValidationMs);
        $evidenceMedian = Spike::median($evidenceMs);
        $verificationMedian = Spike::median($verificationMs);

        return [
            'workload' => 'generated deterministic corpus',
            'shape' => [
                'files' => $files,
                'rowsPerFile' => $rows,
                'mixingRoundsPerRow' => $rounds,
                'repeat' => $repeat,
            ],
            'baseline' => [
                'freshFullMs' => Spike::stats($validationMs),
                'initialPreparationMs' => $initialPreparationMs,
                'preparedValidationMs' => Spike::stats($preparedValidationMs),
                'evidenceProductionOverheadMs' => Spike::stats($evidenceMs),
                'evidenceVerificationMs' => Spike::stats($verificationMs),
                'evidenceBytes' => strlen((string) json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                'aggregateOutputDigest' => $baselineValidation['aggregateOutput'],
                'verdict' => $baselineValidation['verdict'],
            ],
            'economics' => [
                'hypotheticalFullReuseSavingVsPreparedValidationMs' => $preparedMedian - $verificationMedian,
                'hypotheticalFullReuseSavingVsEntirelyFreshMs' => $fullMedian - $verificationMedian,
                'evidenceProductionCostRatioOfPreparedValidation' => $preparedMedian > 0 ? $evidenceMedian / $preparedMedian : 0.0,
                'verificationCostRatioOfPreparedValidation' => $preparedMedian > 0 ? $verificationMedian / $preparedMedian : 0.0,
                'partialDiscoveryMs' => $partialDiscoveryMs,
                'partialExecutionMs' => $partialMs,
                'partialEndToEndMs' => $partialDiscoveryMs + $partialMs,
                'partialExecutionSavingMs' => $preparedMedian - $partialMs,
                'partialEndToEndSavingMs' => $preparedMedian - ($partialDiscoveryMs + $partialMs),
                'partialAffectedElements' => count($affected),
                'partialValidationMatchesExpectedFailure' => $partialValidation['verdict'] === 'failed',
                'partialAuditMs' => $sampleMs,
                'partialAuditElements' => $sampleCount,
                'partialAuditMatchesEvidence' => $sampleMatches,
            ],
            'shadowVerification' => $scenarios,
        ];
    }

    /** @return array<string, string> */
    private function prepare(string $corpus, int $files, int $rows): array
    {
        Spike::ensureDir($corpus);
        $written = [];

        for ($index = 0; $index < $files; $index++) {
            $name = sprintf('element-%04d.data', $index);
            $contents = $this->elementContents($index, $rows);
            $bytes = file_put_contents($corpus . '/' . $name, $contents);

            if ($bytes === false || $bytes !== strlen($contents)) {
                throw new RuntimeException('Cannot write a complete corpus fixture: ' . $name);
            }

            $written[$name] = 'generated';
        }

        return $written;
    }

    private function elementContents(int $index, int $rows): string
    {
        $lines = [];

        for ($row = 0; $row < $rows; $row++) {
            $group = ($index * 31 + $row * 7) % 19;
            $value = (($index + 1) * 811 + ($row + 1) * 173) % 100000 / 1000;
            $weight = (($index + 3) * 389 + ($row + 5) * 97) % 1000 / 1000;
            $lines[] = sprintf('r%03d;%d;%.3F;%.3F', $row, $group, $value, $weight);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string>|null $onlyElements
     * @return array{verdict: string, aggregateOutput: string, elements: array<string, array{output: string, rows: int, checksum: float}>, errors: list<string>}
     */
    private function validate(string $corpus, array $recipe, ?array $onlyElements = null): array
    {
        $files = Spike::filesRecursively($corpus);
        $elements = [];
        $errors = [];
        $aggregate = hash_init('sha256');
        $selected = [];

        if ($onlyElements !== null) {
            foreach ($onlyElements as $element) {
                $selected[$element] = true;
            }
        }

        foreach ($files as $file) {
            $identity = basename($file);

            if ($onlyElements !== null && !array_key_exists($identity, $selected)) {
                continue;
            }

            $contents = trim((string) file_get_contents($file));
            $lines = $contents === '' ? [] : explode("\n", $contents);
            $lineCount = count($lines);
            $elementHash = hash_init('sha256');
            $checksum = 0.0;

            foreach ($lines as $lineIndex => $line) {
                $parts = explode(';', $line);

                if (count($parts) !== 4 || preg_match('/^r\d{3}$/', $parts[0]) !== 1) {
                    $errors[] = $identity . ':' . ($lineIndex + 1) . ' malformed row';
                    continue;
                }

                $value = (float) $parts[2];
                $weight = (float) $parts[3];
                $mixed = $value + $weight;

                for ($round = 0; $round < $recipe['rounds']; $round++) {
                    $mixed = fmod(abs($mixed * 1.61803398875 + $weight * 0.5772156649), 997.0);
                    $mixed = fmod($mixed + (($value * $weight) / ($round + 2.0)), 991.0);
                }

                if (!is_finite($mixed)) {
                    $errors[] = $identity . ':' . ($lineIndex + 1) . ' non-finite characterization';
                }

                $checksum += $mixed;
                hash_update($elementHash, sprintf("%s|%d|%.6F\n", $parts[0], (int) $parts[1], $mixed));
            }

            if ($lineCount !== $recipe['rows']) {
                $errors[] = $identity . ': expected ' . $recipe['rows'] . ' rows, observed ' . $lineCount;
            }

            $output = hash_final($elementHash);
            $elements[$identity] = [
                'output' => $output,
                'rows' => $lineCount,
                'checksum' => $checksum,
            ];
            hash_update($aggregate, $identity . "\0" . $output . "\0");
        }

        return [
            'verdict' => $errors === [] ? 'passed' : 'failed',
            'aggregateOutput' => hash_final($aggregate),
            'elements' => $elements,
            'errors' => $errors,
        ];
    }

    /**
     * @param array{aggregate: string, elements: array<string, string>} $fingerprint
     * @param array{verdict: string, aggregateOutput: string, elements: array<string, array{output: string, rows: int, checksum: float}>} $validation
     * @return array<string, mixed>
     */
    private function evidence(array $recipe, array $fingerprint, array $validation): array
    {
        $elements = [];

        foreach ($fingerprint['elements'] as $identity => $input) {
            $elements[$identity] = [
                'input' => $input,
                'output' => $validation['elements'][$identity]['output'] ?? null,
            ];
        }

        return [
            'schema' => 'expensive-validation-corpus-shadow:1',
            'recipe' => $recipe,
            'recipeHash' => Spike::stableHash($recipe),
            'inputAggregate' => $fingerprint['aggregate'],
            'elements' => $elements,
            'verdict' => $validation['verdict'],
            'characterization' => $validation['aggregateOutput'],
        ];
    }

    /** @param array<string, mixed> $evidence */
    private function accepts(array $evidence, array $recipe, string $corpus): bool
    {
        if (($evidence['recipeHash'] ?? null) !== Spike::stableHash($recipe)) {
            return false;
        }

        $fingerprint = Spike::fingerprintFiles(Spike::filesRecursively($corpus), $corpus);

        return ($evidence['inputAggregate'] ?? null) === $fingerprint['aggregate'];
    }

    /**
     * @param array<string, mixed> $evidence
     * @return array<string, mixed>
     */
    private function scenario(string $name, string $corpus, array $recipe, array $evidence, callable $mutate): array
    {
        $snapshot = [];

        foreach (Spike::filesRecursively($corpus) as $file) {
            $snapshot[basename($file)] = (string) file_get_contents($file);
        }

        $mutate();
        [$hypotheticalAccept, $lookupMs] = Spike::measure(fn (): bool => $this->accepts($evidence, $recipe, $corpus));
        [$fresh, $freshMs] = Spike::measure(fn (): array => $this->validate($corpus, $recipe));

        $sameCharacterization = $fresh['aggregateOutput'] === ($evidence['characterization'] ?? null);
        $wouldExposeFalseReuse = $hypotheticalAccept && (!$sameCharacterization || $fresh['verdict'] !== ($evidence['verdict'] ?? null));

        foreach ($snapshot as $identity => $contents) {
            file_put_contents($corpus . '/' . $identity, $contents);
        }

        foreach (Spike::filesRecursively($corpus) as $file) {
            if (!array_key_exists(basename($file), $snapshot)) {
                unlink($file);
            }
        }

        return [
            'hypotheticalEvidenceAccepted' => $hypotheticalAccept,
            'lookupAndVerificationMs' => $lookupMs,
            'freshValidationStillExecutedMs' => $freshMs,
            'freshVerdict' => $fresh['verdict'],
            'characterizationMatchesPriorEvidence' => $sameCharacterization,
            'wouldExposeFalseReuse' => $wouldExposeFalseReuse,
            'interpretation' => $this->interpretScenario($name, $hypotheticalAccept, $sameCharacterization),
        ];
    }

    private function interpretScenario(string $name, bool $accepted, bool $sameCharacterization): string
    {
        return match ($name) {
            'unrelated-file' => $accepted && $sameCharacterization
                ? 'correct reuse candidate: irrelevant workspace state stayed outside the boundary'
                : 'unexpected invalidation or characterization drift',
            'relevant-input-change', 'new-corpus-element' => !$accepted
                ? 'correct conservative miss: content boundary changed'
                : 'unsafe acceptance: corpus input changed without invalidating evidence',
            'validator-recipe-change', 'environment-change' => !$accepted
                ? 'correct conservative miss: execution recipe changed'
                : 'unsafe acceptance: execution conditions changed without invalidating evidence',
            default => 'unclassified scenario',
        };
    }

    private function remove(string $path): void
    {
        if (is_link($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;

            if (is_link($child) || !is_dir($child)) {
                unlink($child);

                continue;
            }

            $this->remove($child);
        }

        rmdir($path);
    }
}
