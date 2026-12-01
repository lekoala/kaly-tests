<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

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
 * Applies the opt-in success cache around execution.
 *
 * The supervisor owns reuse. Workers only execute the cases they receive, so
 * the worker protocol and scheduler do not need to know that caching exists.
 *
 * @internal
 */
final class SuccessCache
{
    public function __construct(
        private readonly SuccessCacheStore $store,
        private readonly CacheFingerprinter $fingerprinter,
        private readonly CacheStats $stats,
    ) {}

    /**
     * @param list<TestPlan> $plans
     * @param list<string> $previousFailureIds
     */
    public function apply(array $plans, array $previousFailureIds): CacheApplication
    {
        $remainingPlans = [];
        $cachedResults = [];
        $executedFingerprints = [];

        foreach ($plans as $plan) {
            if ($plan->definition->cacheableClasses() === null) {
                $remainingPlans[] = $plan;

                continue;
            }

            $definitionFingerprint = null;
            $definitionError = null;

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

                $forced = $this->stats->refresh
                    || $this->stats->reuseDisabled
                    || $this->isPreviousFailure($plan, $case, $previousFailureIds);

                if (!$forced) {
                    $startedAt = hrtime(true);
                    $lookup = $this->store->read($caseFingerprint->key, $case->id);
                    $this->stats->timing->readMs += $this->elapsedMs($startedAt);

                    if ($lookup->corrupt) {
                        $this->stats->counters->corrupt++;
                    }

                    if ($lookup->hit !== null) {
                        $this->stats->counters->hits++;
                        $this->stats->timing->avoidedMs += $lookup->hit->durationMs;
                        $cachedResults[] = new TestResult(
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
                            $lookup->hit->assertions,
                            $lookup->hit->durationMs,
                        );

                        continue;
                    }

                    $this->stats->counters->misses++;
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

        return new CacheApplication($remainingPlans, $cachedResults, $executedFingerprints);
    }

    /**
     * @param list<TestResult> $results
     * @param array<string, CaseFingerprint> $executedFingerprints
     */
    public function storeSuccessfulResults(array $results, array $executedFingerprints): void
    {
        /** @var array<int, bool> $stableDefinitions */
        $stableDefinitions = [];

        foreach ($results as $result) {
            if ($result->status !== TestStatus::Passed || !isset($executedFingerprints[$result->id])) {
                continue;
            }

            $fingerprint = $executedFingerprints[$result->id];
            $definitionId = spl_object_id($fingerprint->definition);

            if (!array_key_exists($definitionId, $stableDefinitions)) {
                $startedAt = hrtime(true);
                $stableDefinitions[$definitionId] = $fingerprint->definition->inputsUnchanged($this->fingerprinter->hasher());
                $this->stats->timing->fingerprintMs += $this->elapsedMs($startedAt);
            }

            if (!$stableDefinitions[$definitionId]) {
                $this->stats->counters->unstable++;

                continue;
            }

            $startedAt = hrtime(true);
            $written = $this->store->write(
                $fingerprint->key,
                $result->id,
                CachedSuccess::fromResult($result),
            );
            $this->stats->timing->writeMs += $this->elapsedMs($startedAt);

            if ($written) {
                $this->stats->counters->writes++;
            } else {
                $this->stats->counters->errors++;
            }
        }
    }

    /**
     * @param list<TestResult> $cachedResults
     * @param list<TestResult> $executedResults
     * @param list<string> $expectedIds
     * @return list<TestResult>
     */
    public function mergeResults(array $cachedResults, array $executedResults, array $expectedIds): array
    {
        $byId = [];

        foreach (array_merge($cachedResults, $executedResults) as $result) {
            $byId[$result->id] = $result;
        }

        $ordered = [];
        $seen = [];

        foreach ($expectedIds as $id) {
            if (!isset($byId[$id])) {
                continue;
            }

            $ordered[] = $byId[$id];
            $seen[$id] = true;
        }

        foreach (array_merge($cachedResults, $executedResults) as $result) {
            if (!isset($seen[$result->id])) {
                $ordered[] = $result;
                $seen[$result->id] = true;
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
