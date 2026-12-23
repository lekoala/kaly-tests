<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;

use function array_slice;
use function count;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function str_pad;
use function strcmp;
use function strpos;
use function strtoupper;
use function substr;
use function usort;

use const STR_PAD_RIGHT;

/** @internal */
final class TextReporter
{
    public const DEFAULT_SLOWEST_MS = 100;

    public function __construct(
        private readonly bool $color = false,
    ) {}

    /**
     * @param array<string, array{id: string, title: string}|null>|null $catalogMetadata
     */
    public function report(
        RunResult $result,
        ?array $catalogMetadata = null,
        int $slowest = 5,
        int $slowestMs = self::DEFAULT_SLOWEST_MS,
    ): string
    {
        /** @var list<string> $lines */
        $lines = [];

        foreach ($result->planningErrors as $error) {
            $lines[] = $this->paint(sprintf('PLAN    %s: %s', VisibleText::of($error['id']), VisibleText::of($error['message'])), '31');
        }

        foreach ($result->runtimeErrors as $error) {
            $lines[] = $this->paint(sprintf('RUNTIME %s: %s', VisibleText::of($error['id']), VisibleText::of($error['message'])), '31');
        }

        foreach ($result->missingIds() as $id) {
            $lines[] = $this->paint(sprintf('MISSING %s: planned case produced no result', VisibleText::of($id)), '31');
        }

        /** @var list<array{class: ?string, label: string, rawLabel: string, method: string, rawMethod: string}> $displayCases */
        $displayCases = [];
        /** @var array<string, list<int>> $classGroups */
        $classGroups = [];
        /** @var array<string, array<string, array<string, true>>> $methodVariants */
        $methodVariants = [];

        foreach ($result->results as $index => $case) {
            $display = $this->classDisplayParts($case->id);
            $displayCases[$index] = $display;

            if ($display['class'] === null) {
                continue;
            }

            $classGroups[$display['class']][] = $index;
            $methodVariants[$display['class']][$display['method']][$display['rawMethod']] = true;
        }

        /** @var array<string, true> $emittedClasses */
        $emittedClasses = [];

        foreach ($result->results as $index => $case) {
            $display = $displayCases[$index];

            if ($display['class'] === null) {
                $this->appendCaseLines($lines, $case, VisibleText::of($case->id), $catalogMetadata);
                continue;
            }

            if (isset($emittedClasses[$display['class']])) {
                continue;
            }

            $emittedClasses[$display['class']] = true;
            $lines[] = VisibleText::of($display['class']);

            foreach ($classGroups[$display['class']] as $groupIndex) {
                $groupCase = $result->results[$groupIndex];
                $groupDisplay = $displayCases[$groupIndex];
                $label = $groupDisplay['label'];

                // Display normalization must never merge two distinct methods.
                if (count($methodVariants[$display['class']][$groupDisplay['method']] ?? []) > 1) {
                    $label = $groupDisplay['rawLabel'];
                }

                $this->appendCaseLines($lines, $groupCase, VisibleText::of($label), $catalogMetadata);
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
            $performanceLines = $this->performanceLines($result, $slowest, $slowestMs);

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

        $lines[] = $result->summaryLine();

        return implode("\n", $lines) . "\n";
    }

    /** @return list<string> */
    private function performanceLines(RunResult $result, int $limit, int $thresholdMs): array
    {
        $cases = [];

        foreach ($result->results as $case) {
            if ($case->durationMs <= 0.0 || $case->durationMs < (float) $thresholdMs) {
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
                    VisibleText::of($case->id),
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

            if ($totalMs <= 0.0 || $totalMs < (float) $thresholdMs) {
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
                    VisibleText::of($resource['id']),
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

    /**
     * @param list<string> $lines
     * @param array<string, array{id: string, title: string}|null>|null $catalogMetadata
     */
    private function appendCaseLines(array &$lines, TestResult $case, string $label, ?array $catalogMetadata): void
    {
        $catalog = $catalogMetadata[$case->id] ?? null;
        $lines[] = sprintf('%s %s%s', $this->statusPrefix($case->status), $label, $catalog === null ? '' : ' — ' . VisibleText::of($catalog['title']));

        if (in_array($case->status, [TestStatus::Failed, TestStatus::Error, TestStatus::Risky], true)) {
            $lines[] = '        id: ' . VisibleText::of($case->id);
        }

        if ($case->message !== '') {
            // Failure line feeds are report layout; controls inside each line stay visible.
            foreach (explode("\n", $case->message) as $messageLine) {
                $lines[] = '        ' . VisibleText::of($messageLine);
            }
        }

        if ($case->location !== null) {
            $lines[] = '        at ' . VisibleText::of($case->location);
        }
    }

    /** @return array{class: ?string, label: string, rawLabel: string, method: string, rawMethod: string} */
    private function classDisplayParts(string $id): array
    {
        $separator = strpos($id, '::');

        if ($separator === false) {
            return ['class' => null, 'label' => $id, 'rawLabel' => $id, 'method' => $id, 'rawMethod' => $id];
        }

        $class = substr($id, 0, $separator);

        if (str_ends_with($class, '.php')) {
            return ['class' => null, 'label' => $id, 'rawLabel' => $id, 'method' => $id, 'rawMethod' => $id];
        }

        $rawLabel = substr($id, $separator + 2);
        $methodEnd = strpos($rawLabel, '::');
        $method = $methodEnd === false ? $rawLabel : substr($rawLabel, 0, $methodEnd);
        $suffix = $methodEnd === false ? '' : substr($rawLabel, $methodEnd);
        $displayMethod = $method;

        if (preg_match('/^test(?=\p{Lu})/u', $method) === 1) {
            $displayMethod = substr($method, 4);
        }

        return [
            'class' => $class,
            'label' => $displayMethod . $suffix,
            'rawLabel' => $rawLabel,
            'method' => $displayMethod,
            'rawMethod' => $method,
        ];
    }

    private function statusPrefix(TestStatus $status): string
    {
        [$symbol, $color] = match ($status) {
            TestStatus::Passed => ["\u{2713}", '32'],
            TestStatus::Failed, TestStatus::Error => ["\u{2717}", '31'],
            TestStatus::Skipped => ['-', '90'],
            TestStatus::Risky => ['!', '33'],
        };

        return $this->paint($symbol . ' ' . str_pad(strtoupper($status->value), 7, ' ', STR_PAD_RIGHT), $color);
    }

    private function paint(string $text, string $color): string
    {
        if (!$this->color) {
            return $text;
        }

        return "\033[" . $color . 'm' . $text . "\033[0m";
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
