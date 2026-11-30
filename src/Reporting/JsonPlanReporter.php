<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Planning\PlanningResult;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Selection\Selection;

use function array_key_exists;
use function array_keys;
use function count;

/**
 * @internal Planning document (kind: plan), distinct from the execution report.
 */
final class JsonPlanReporter
{
    /**
     * @param array<string, float> $phases
     * @param array{selection: string, inventoryRestricted: bool, filtered: bool}|null $scope
     * @return array<string, mixed>
     */
    public function document(
        PlanningResult $planning,
        array $phases,
        ?Selection $selection,
        ?array $scope,
        RunContext $runContext,
        ResourceDefinitions $resources,
        ?string $emptyReason = null,
    ): array {
        $cases = 0;
        $tests = [];
        $resourceScopes = [];

        foreach ($planning->plans as $plan) {
            $planResources = [];
            $caseIds = [];

            foreach ($plan->cases as $case) {
                ++$cases;
                $caseIds[] = $case->id;

                foreach ($case->resourceIds as $id) {
                    $planResources[$id] = true;

                    // Runtime contexts are provided by the runtime, not by the
                    // composition, so they have no declared lifetime.
                    if (!array_key_exists($id, $resourceScopes) && $resources->has($id)) {
                        $resourceScopes[$id] = $resources->scopeFor($id)->value;
                    }
                }
            }

            $tests[] = [
                'id' => $plan->id,
                'file' => $plan->file,
                'resources' => array_keys($planResources),
                'tags' => $plan->tags(),
                'cases' => count($plan->cases),
                'caseIds' => $caseIds,
                'skip' => $plan->skipReason,
            ];
        }

        return [
            'schemaVersion' => 1,
            'kind' => 'plan',
            'runId' => $runContext->id,
            'composition' => $runContext->composition,
            'phases' => $phases,
            'selection' => SelectionDocument::from($selection),
            'scope' => $scope,
            'resourceScopes' => (object) $resourceScopes,
            'totals' => [
                'definitions' => count($planning->plans),
                'cases' => $cases,
                'planningErrors' => count($planning->errors),
            ],
            'tests' => $tests,
            'planningErrors' => $planning->errors,
            'emptyReason' => $emptyReason,
        ];
    }
}
