<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\TestPlan;

use function array_key_exists;
use function array_merge;
use function count;
use function hrtime;
use function in_array;
use function spl_object_id;
use function str_starts_with;

/**
 * Decides whether existing evidence is acceptable or a case must execute.
 *
 * The supervisor owns reuse. Workers only execute the cases they receive and
 * never read, write or publish evidence. In parallel mode the supervisor makes
 * the reuse decision after worker environments are reported and before units
 * are dispatched.
 *
 * @internal
 */
final class Verification
{
    /**
     * @param array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>> $evidence
     */
    public function __construct(
        private readonly ValidationFingerprinter $fingerprinter,
        private readonly VerificationStats $stats,
        private readonly array $evidence = [],
        private readonly ?EvidenceManifestBuilder $builder = null,
    ) {}

    /**
     * @param list<TestPlan> $plans
     * @param list<string> $previousFailureIds
     */
    public function apply(array $plans, array $previousFailureIds): VerificationApplication
    {
        $remainingPlans = [];
        $reusedResults = [];
        $executedFingerprints = [];

        foreach ($plans as $plan) {
            if ($plan->definition->reusableClasses() === null) {
                $remainingPlans[] = $plan;

                continue;
            }

            $definitionFingerprint = null;
            $definitionError = null;
            $source = TestSource::fromDefinition($plan->definition, null);
            $definitionLocation = $source->declaration();
            $callbackLocation = $source->callback();

            if ($plan->skipReason !== null) {
                $definitionError = 'declarative skip';
            } else {
                $startedAt = hrtime(true);
                $definition = $this->fingerprinter->forDefinition($plan);
                $this->stats->timing->fingerprintMs += $this->elapsedMs($startedAt);
                $definitionFingerprint = $definition['fingerprint'];
                $definitionError = $definition['error'];
            }

            $executeCases = [];

            foreach ($plan->cases as $case) {
                $caseFingerprint = null;
                $error = $definitionError;

                if ($error === null && $definitionFingerprint !== null) {
                    $startedAt = hrtime(true);
                    $caseResult = $this->fingerprinter->forCase($definitionFingerprint, $case);
                    $this->stats->timing->fingerprintMs += $this->elapsedMs($startedAt);
                    $caseFingerprint = $caseResult['fingerprint'];
                    $error = $caseResult['error'];
                }

                if ($error !== null || $caseFingerprint === null) {
                    $this->stats->counters->ineligible++;
                    $executeCases[] = $case;

                    continue;
                }

                $forced = $this->stats->reuseDisabled
                    || $this->isPreviousFailure($plan, $case, $previousFailureIds);

                $record = null;

                if (!$forced) {
                    $startedAt = hrtime(true);
                    $record = $this->evidence[$case->id][$caseFingerprint->key] ?? null;
                    $this->stats->timing->readMs += $this->elapsedMs($startedAt);

                    if ($record !== null) {
                        $this->stats->counters->reused++;
                        $this->builder?->carryForward($caseFingerprint->key, $case->id, $record);
                        $reusedResults[] = new TestResult(
                            $case->id,
                            TestStatus::Passed,
                            '',
                            0,
                            0.0,
                            0.0,
                            0.0,
                            0.0,
                            [],
                            null,
                            null,
                            true,
                            $record['assertions'],
                            0.0,
                            'git-notes',
                            $record['provenance']['commit'],
                            $record['provenance']['producer'],
                            definitionLocation: $definitionLocation,
                            callbackLocation: $callbackLocation,
                        );

                        continue;
                    }

                    $this->stats->counters->missing++;
                } else {
                    $this->stats->counters->forced++;
                }

                $executeCases[] = $case;
                $executedFingerprints[$case->id] = $caseFingerprint;
            }

            if (count($executeCases) === count($plan->cases)) {
                $remainingPlans[] = $plan;

                continue;
            }

            if ($executeCases !== []) {
                $remainingPlans[] = new TestPlan(
                    $plan->id,
                    $plan->file,
                    $plan->definition,
                    $executeCases,
                    $plan->skipReason,
                );
            }
        }

        return new VerificationApplication($remainingPlans, $reusedResults, $executedFingerprints);
    }

    /**
     * Records only fresh passing executions. Reused evidence is carried
     * forward in apply() and is never presented as a new execution.
     *
     * @param list<TestResult> $results
     * @param array<string, CaseFingerprint> $executedFingerprints
     * @return list<string> Attestation errors that must make the run unsuccessful.
     */
    public function collectExecutedEvidence(
        array $results,
        array $executedFingerprints,
        string $commit,
        string $producer,
        bool $requireWorkerAttestation = false,
    ): array {
        if ($this->builder === null) {
            return [];
        }

        $errors = [];

        /** @var array<int, bool> $stableDefinitions */
        $stableDefinitions = [];

        foreach ($results as $result) {
            if ($result->status !== TestStatus::Passed || !isset($executedFingerprints[$result->id])) {
                continue;
            }

            $fingerprint = $executedFingerprints[$result->id];

            if (($requireWorkerAttestation || $result->validationDatasetHash !== null)
                && $result->validationDatasetHash !== $fingerprint->datasetHash
            ) {
                $this->stats->counters->unstable++;
                $errors[] = 'Worker dataset fingerprint does not match the supervisor fingerprint for "' . $result->id . '".';

                continue;
            }

            if (!$requireWorkerAttestation
                && ($result->validationEnvironmentBefore !== null || $result->validationEnvironmentAfter !== null)
                && ($result->validationEnvironmentBefore !== $result->validationEnvironmentAfter
                    || $result->validationEnvironmentBefore !== $this->fingerprinter->mutableEnvironmentBaseline())
            ) {
                $this->stats->counters->unstable++;

                continue;
            }

            $definitionId = spl_object_id($fingerprint->definition);

            if (!array_key_exists($definitionId, $stableDefinitions)) {
                $startedAt = hrtime(true);
                $stableDefinitions[$definitionId] = $this->fingerprinter->inputsUnchanged($fingerprint->definition);
                $this->stats->timing->fingerprintMs += $this->elapsedMs($startedAt);
            }

            if (!$stableDefinitions[$definitionId]) {
                $this->stats->counters->unstable++;

                continue;
            }

            $startedAt = hrtime(true);
            $this->builder->recordExecution($fingerprint->key, $result->id, $result, $commit, $producer);
            $this->stats->timing->writeMs += $this->elapsedMs($startedAt);
            $this->stats->counters->written++;
        }

        return $errors;
    }

    /**
     * @param list<TestResult> $reusedResults
     * @param list<TestResult> $executedResults
     * @param list<string> $expectedIds
     * @return list<TestResult>
     */
    public function mergeResults(array $reusedResults, array $executedResults, array $expectedIds): array
    {
        $allResults = array_merge($reusedResults, $executedResults);
        $firstIndexById = [];

        foreach ($allResults as $index => $result) {
            if (!isset($firstIndexById[$result->id])) {
                $firstIndexById[$result->id] = $index;
            }
        }

        $ordered = [];
        $consumed = [];

        foreach ($expectedIds as $id) {
            if (!isset($firstIndexById[$id])) {
                continue;
            }

            $index = $firstIndexById[$id];
            $ordered[] = $allResults[$index];
            $consumed[$index] = true;
        }

        foreach ($allResults as $index => $result) {
            if (!isset($consumed[$index])) {
                $ordered[] = $result;
            }
        }

        return $ordered;
    }

    /** @param list<string> $previousFailureIds */
    private function isPreviousFailure(TestPlan $plan, CasePlan $case, array $previousFailureIds): bool
    {
        if (in_array($case->id, $previousFailureIds, true) || in_array($plan->id, $previousFailureIds, true)) {
            return true;
        }

        foreach ($previousFailureIds as $id) {
            if (str_starts_with($id, $plan->id . '::')) {
                return true;
            }
        }

        return false;
    }

    private function elapsedMs(float|int $startedAt): float
    {
        return (hrtime(true) - $startedAt) / 1_000_000;
    }
}
