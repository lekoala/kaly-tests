<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Throwable;

use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Compact validation evidence associated with a commit through Git Notes.
 *
 * The commit contextualizes evidence and lets Git transport it. It is never
 * part of a case fingerprint: effective behavior inputs determine validity.
 * Volatile durations and timestamps are deliberately excluded.
 *
 * @internal
 */
final class EvidenceManifest
{
    public const int SCHEMA_VERSION = 2;

    /**
     * @param array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>> $cases
     */
    public static function encode(string $commit, string $producer, array $cases): ?string
    {
        ksort($cases);

        foreach ($cases as $caseId => $records) {
            ksort($records);
            $cases[$caseId] = $records;
        }

        try {
            return json_encode([
                'schemaVersion' => self::SCHEMA_VERSION,
                'commit' => $commit,
                'producer' => $producer,
                'cases' => $cases,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{producer: string, cases: array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>>}|null
     */
    public static function decode(string $contents, string $expectedCommit): ?array
    {
        try {
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (!is_array($document)
            || ($document['schemaVersion'] ?? null) !== self::SCHEMA_VERSION
            || ($document['commit'] ?? null) !== $expectedCommit
            || !isset($document['cases'])
            || !is_array($document['cases'])
        ) {
            return null;
        }

        $producer = $document['producer'] ?? 'unknown';

        if (!is_string($producer) || $producer === '') {
            return null;
        }

        $cases = [];

        foreach ($document['cases'] as $caseId => $records) {
            if (!is_string($caseId) || !is_array($records)) {
                continue;
            }

            foreach ($records as $evidenceKey => $payload) {
                if (!is_string($evidenceKey)
                    || preg_match('/^[0-9a-f]{64}$/', $evidenceKey) !== 1
                    || !is_array($payload)
                ) {
                    continue;
                }

                $assertions = $payload['assertions'] ?? null;
                $provenance = $payload['provenance'] ?? null;
                $provenanceCommit = is_array($provenance) ? ($provenance['commit'] ?? null) : null;
                $provenanceProducer = is_array($provenance) ? ($provenance['producer'] ?? null) : null;

                if (!is_int($assertions)
                    || $assertions < 0
                    || !is_string($provenanceCommit)
                    || preg_match('/^[0-9a-f]{40,64}$/', $provenanceCommit) !== 1
                    || !is_string($provenanceProducer)
                    || $provenanceProducer === ''
                ) {
                    continue;
                }

                $cases[$caseId][$evidenceKey] = [
                    'assertions' => $assertions,
                    'provenance' => ['commit' => $provenanceCommit, 'producer' => $provenanceProducer],
                ];
            }
        }

        return ['producer' => $producer, 'cases' => $cases];
    }
}
