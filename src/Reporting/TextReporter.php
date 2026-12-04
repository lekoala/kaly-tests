<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\RunResult;

use function count;
use function explode;
use function implode;
use function sprintf;
use function strtoupper;

/** @internal */
final class TextReporter
{
    /**
     * @param array<string, array{id: string, title: string}|null>|null $catalogMetadata
     */
    public function report(RunResult $result, bool $allowRisky, ?array $catalogMetadata = null): string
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
                ? ($case->evidenceSource === 'git-notes' ? 'REUSED' : 'CACHED')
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

        if (($result->runContext?->workerCount ?? 1) > 1 && count($result->workers) > 0) {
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

        $lines[] = $result->summaryLine($allowRisky);

        return implode("\n", $lines) . "\n";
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
