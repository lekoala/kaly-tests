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
        ?array $cache = null,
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
            'cache' => $cache,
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
                'cacheStatus' => $case->cacheHit ? 'hit' : 'executed',
                'cachedAssertions' => $case->cacheHit ? $case->cachedAssertions : null,
                'cacheAvoidedMs' => $case->cacheHit ? $case->cacheAvoidedMs : null,
            ], $result->results),
        ];
    }
}
