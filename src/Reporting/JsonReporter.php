<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Selection\Selection;

use function array_map;
use function count;

/** @internal */
final class JsonReporter
{
    /**
     * @param array<string, float> $phases
     * @param array{selection: string, inventoryRestricted: bool, filtered: bool}|null $scope
     */
    public function document(
        RunResult $result,
        array $phases,
        ?Selection $selection = null,
        ?array $scope = null,
        ?string $emptyReason = null,
        ?array $verification = null,
    ): array {
        $totals = $result->counts();
        $totals['assertions'] = $result->assertions();
        $totals['timeMs'] = $result->durationMs;
        $totals['expected'] = count($result->expectedIds);
        $totals['missing'] = count($result->missingIds());

        return [
            'schemaVersion' => 1,
            'kind' => 'run',
            'runId' => $result->runContext?->id,
            'composition' => $result->runContext?->composition,
            'workerCount' => $result->runContext?->workerCount ?? 1,
            'totals' => $totals,
            'phases' => $phases,
            'planningErrors' => $result->planningErrors,
            'runtimeErrors' => $result->runtimeErrors,
            'missing' => $result->missingIds(),
            'emptyReason' => $emptyReason,
            'scope' => $scope,
            'workerResources' => $result->workerResources,
            'workers' => $result->workers,
            'resourceStats' => $result->resourceStats,
            'verification' => $verification,
            'selection' => SelectionDocument::from($selection),
            'tests' => array_map(static fn ($case): array => [
                'id' => $case->id,
                'status' => $case->status->value,
                'message' => $case->message,
                'location' => $case->location,
                'assertions' => $case->assertions,
                'durationMs' => $case->durationMs,
                'acquisitionMs' => $case->acquisitionMs,
                'testMs' => $case->testMs,
                'cleanupMs' => $case->cleanupMs,
                'resources' => $case->resources,
                'workerId' => $case->workerId,
                'evidenceStatus' => $case->evidenceReused
                    ? 'validation-reuse'
                    : 'executed',
                'evidenceAssertions' => $case->evidenceReused ? $case->evidenceAssertions : null,
                'evidenceAvoidedMs' => $case->evidenceReused ? $case->evidenceAvoidedMs : null,
                'evidenceSource' => $case->evidenceReused ? $case->evidenceSource : null,
                'evidenceCommit' => $case->evidenceReused ? $case->evidenceCommit : null,
                'evidenceProducer' => $case->evidenceReused ? $case->evidenceProducer : null,
            ], $result->results),
        ];
    }
}
