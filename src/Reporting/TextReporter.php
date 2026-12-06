<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\TestResult;

use function array_slice;
use function count;
use function explode;
use function implode;
use function sprintf;
use function strcmp;
use function strtoupper;
use function usort;

/** @internal */
final class TextReporter
{
    /**
     * @param array<string, array{id: string, title: string}|null>|null $catalogMetadata
     */
    public function report(RunResult $result, bool $allowRisky, ?array $catalogMetadata = null, int $slowest = 5): string
    {
        $lines = [];

        foreach ($result->planningErrors as $error) {
            $lines[] = sprintf('PLAN    %s: %s', $error['id'], $error['message']);
        }

        foreach ($result->runtimeErrors as $error) {
            $lines[] = sprintf('RUNTIME %s: %s', $error['id'], $error['message']);
        }

        foreach ($result->missingIds() as $id) {
            $lines[] = sprintf('MISSING %s: planned case produced no result', $id);
        }

        foreach ($result->results as $case) {
            $label = $case->evidenceReused
                ? ('CACHED')
                : strtoupper($case->status->value);
            $catalog = $catalogMetadata[$case->id] ?? null;
            $lines[] = sprintf('%-7s %s%s', $label, $case->id, $catalog === null ? '' : ' — ' . $catalog['title']);

            if ($case->message !== '') {
                foreach (explode("\n", $case->message) as $messageLine) {
                    $lines[] = '        ' . $messageLine;
                }
            }

            if ($case->location !== null) {
                $lines[] = '        at ' . $case->location;
            }
        }

        $lines[] = '';

        $hasWorkerSummary = ($result->runContext?->workerCount ?? 1) > 1 && count($result->workers) > 0;

        if ($hasWorkerSummary) {
            foreach ($result->workers as $worker) {
                $lines[] = sprintf(
                    'Worker #%d (pid %d): %d cases, %.1f ms (busy %.1f ms, idle %.1f ms) [%s]',
                    $worker['id'],
                    $worker['pid'],
                    $worker['cases'],
                    $worker['durationMs'],
                    $worker['busyMs'],
                    $worker['idleMs'],
                    $worker['status'],
                );
            }
        }

        if ($slowest > 0) {
            $performanceLines = $this->performanceLines($result, $slowest);

            if ($performanceLines !== [] && $hasWorkerSummary) {
                $lines[] = '';
            }

            foreach ($performanceLines as $line) {
                $lines[] = $line;
            }

            if ($performanceLines !== []) {
                $lines[] = '';
            }
        }

        $lines[] = $result->summaryLine($allowRisky);

        return implode("\n", $lines) . "\n";
    }

    /** @return list<string> */
    private function performanceLines(RunResult $result, int $limit): array
    {
        $cases = [];

        foreach ($result->results as $case) {
            if ($case->evidenceReused || $case->durationMs <= 0.0) {
                continue;
            }

            $cases[] = $case;
        }

        usort(
            $cases,
            static fn (TestResult $left, TestResult $right): int => ($right->durationMs <=> $left->durationMs) ?: strcmp($left->id, $right->id),
        );

        $lines = [];
        $slowestCases = array_slice($cases, 0, $limit);

        if ($slowestCases !== []) {
            $lines[] = 'Slowest cases:';

            foreach ($slowestCases as $case) {
                $lines[] = sprintf(
                    '  %.1f ms %s (acquisition %.1f ms, test %.1f ms, cleanup %.1f ms)',
                    $case->durationMs,
                    $case->id,
                    $case->acquisitionMs,
                    $case->testMs,
                    $case->cleanupMs,
                );
            }
        }

        /** @var list<array{id: string, totalMs: float, scope: string, acquisitions: int, acquisitionMs: float, cleanupMs: float}> $resources */
        $resources = [];

        foreach ($result->resourceStats as $id => $stats) {
            $totalMs = $stats['acquisitionMs'] + $stats['cleanupMs'];

            if ($totalMs <= 0.0) {
                continue;
            }

            $resources[] = [
                'id' => $id,
                'totalMs' => $totalMs,
                'scope' => $stats['scope'],
                'acquisitions' => $stats['acquisitions'],
                'acquisitionMs' => $stats['acquisitionMs'],
                'cleanupMs' => $stats['cleanupMs'],
            ];
        }

        usort(
            $resources,
            static fn (array $left, array $right): int => ($right['totalMs'] <=> $left['totalMs']) ?: strcmp($left['id'], $right['id']),
        );

        $costliestResources = array_slice($resources, 0, $limit);

        if ($costliestResources !== []) {
            $lines[] = 'Resource costs:';

            foreach ($costliestResources as $resource) {
                $lines[] = sprintf(
                    '  %.1f ms %s (%s scope, %d acquisition%s, acquisition %.1f ms, cleanup %.1f ms)',
                    $resource['totalMs'],
                    $resource['id'],
                    $resource['scope'],
                    $resource['acquisitions'],
                    $resource['acquisitions'] === 1 ? '' : 's',
                    $resource['acquisitionMs'],
                    $resource['cleanupMs'],
                );
            }
        }

        return $lines;
    }

    /** @param array<string, float> $phases */
    public function phasesLine(array $phases): string
    {
        return sprintf(
            'Phases: selection %.1f ms, discovery %.1f ms, planning %.1f ms, execution %.1f ms '
            . '(acquisition %.1f ms, test %.1f ms, cleanup %.1f ms)',
            $phases['selectionMs'] ?? 0.0,
            $phases['discoveryMs'] ?? 0.0,
            $phases['planningMs'] ?? 0.0,
            $phases['executionMs'] ?? 0.0,
            $phases['acquisitionMs'] ?? 0.0,
            $phases['testMs'] ?? 0.0,
            $phases['cleanupMs'] ?? 0.0,
        );
    }
}
