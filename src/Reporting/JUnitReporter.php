<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Execution\RunResult;
use Kaly\Tests\Execution\TestResult;
use Kaly\Tests\Execution\TestStatus;

use function count;
use function explode;
use function htmlspecialchars;
use function implode;
use function preg_replace;
use function sprintf;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * Emits a JUnit XML report from the consolidated RunResult.
 *
 * Suites are organized by logical composition and test file rather than by
 * worker process, so a test's CI identity stays stable across parallel runs.
 *
 * @internal
 */
final class JUnitReporter
{
    public function report(RunResult $result, bool $allowRisky = false): string
    {
        $composition = $result->runContext?->composition ?? 'default';
        /** @var array<string, list<TestResult>> $byFile */
        $byFile = [];

        foreach ($result->results as $case) {
            $file = explode('::', $case->id, 2)[0];
            $byFile[$file][] = $case;
        }

        $totalTests = 0;
        $totalFailures = 0;
        $totalErrors = 0;
        $totalSkipped = 0;
        $suitesXml = [];

        foreach ($byFile as $file => $cases) {
            $suiteFailures = 0;
            $suiteErrors = 0;
            $suiteSkipped = 0;
            $suiteTime = 0.0;
            $casesXml = [];

            foreach ($cases as $case) {
                $totalTests++;
                $caseTime = $case->durationMs / 1_000.0;
                $suiteTime += $caseTime;
                $parts = explode('::', $case->id, 2);
                $caseName = $parts[1] ?? $case->id;

                $attributes = sprintf(
                    'name="%s" classname="%s" assertions="%d" time="%.6F"',
                    $this->escape($caseName),
                    $this->escape($file),
                    $case->assertions,
                    $caseTime,
                );

                if ($case->status === TestStatus::Passed) {
                    if ($case->evidenceReused) {
                        $marker = $case->evidenceSource === 'git-notes' ? 'validation reuse' : 'validation reuse';
                        $casesXml[] = '    <testcase ' . $attributes . ">\n"
                            . '      <system-out>' . $marker . '</system-out>' . "\n"
                            . '    </testcase>';
                    } else {
                        $casesXml[] = '    <testcase ' . $attributes . '/>';
                    }

                    continue;
                }

                if ($case->status === TestStatus::Skipped) {
                    $suiteSkipped++;
                    $totalSkipped++;
                    $skipAttr = $case->message !== ''
                        ? ' message="' . $this->escape($case->message) . '"'
                        : '';
                    $casesXml[] = '    <testcase ' . $attributes . ">\n"
                        . '      <skipped' . $skipAttr . "/>\n"
                        . '    </testcase>';

                    continue;
                }

                if ($case->status === TestStatus::Risky && $allowRisky) {
                    $casesXml[] = '    <testcase ' . $attributes . '/>';

                    continue;
                }

                $body = $case->location !== null
                    ? ($case->message !== '' ? $case->message . "\nat " . $case->location : 'at ' . $case->location)
                    : $case->message;

                if ($case->status === TestStatus::Failed) {
                    $suiteFailures++;
                    $totalFailures++;
                    $casesXml[] = '    <testcase ' . $attributes . ">\n"
                        . '      <failure message="' . $this->escape($this->firstLine($case->message)) . '" type="AssertionFailure">'
                        . $this->escape($body)
                        . "</failure>\n"
                        . '    </testcase>';

                    continue;
                }

                $suiteErrors++;
                $totalErrors++;
                $type = $case->status === TestStatus::Risky ? 'Risky' : 'Error';
                $casesXml[] = '    <testcase ' . $attributes . ">\n"
                    . '      <error message="' . $this->escape($this->firstLine($case->message)) . '" type="' . $type . '">'
                    . $this->escape($body)
                    . "</error>\n"
                    . '    </testcase>';
            }

            $suitesXml[] = sprintf(
                '  <testsuite name="%s" tests="%d" failures="%d" errors="%d" skipped="%d" time="%.6F">',
                $this->escape($file),
                count($cases),
                $suiteFailures,
                $suiteErrors,
                $suiteSkipped,
                $suiteTime,
            ) . "\n" . implode("\n", $casesXml) . "\n  </testsuite>";
        }

        $syntheticCases = $this->syntheticErrorCases($result);

        if ($syntheticCases !== []) {
            $syntheticCount = count($syntheticCases);
            $totalTests += $syntheticCount;
            $totalErrors += $syntheticCount;
            $suitesXml[] = sprintf(
                '  <testsuite name="%s" tests="%d" failures="0" errors="%d" skipped="0" time="0.000000">',
                $this->escape('<runtime>'),
                $syntheticCount,
                $syntheticCount,
            ) . "\n" . implode("\n", $syntheticCases) . "\n  </testsuite>";
        }

        $header = sprintf(
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<testsuites name="%s" tests="%d" failures="%d" errors="%d" skipped="%d" time="%.6F">',
            $this->escape($composition),
            $totalTests,
            $totalFailures,
            $totalErrors,
            $totalSkipped,
            $result->durationMs / 1_000.0,
        );

        if ($suitesXml === []) {
            return $header . "\n</testsuites>\n";
        }

        return $header . "\n" . implode("\n", $suitesXml) . "\n</testsuites>\n";
    }

    /** @return list<string> */
    private function syntheticErrorCases(RunResult $result): array
    {
        $cases = [];

        foreach ($result->planningErrors as $error) {
            $cases[] = $this->syntheticErrorCase('planning', $error['id'], 'PlanningError', $error['message']);
        }

        foreach ($result->runtimeErrors as $error) {
            $cases[] = $this->syntheticErrorCase('runtime', $error['id'], 'RuntimeError', $error['message']);
        }

        foreach ($result->missingIds() as $id) {
            $cases[] = $this->syntheticErrorCase('missing', $id, 'MissingResult', 'Planned case produced no result.');
        }

        return $cases;
    }

    private function syntheticErrorCase(string $className, string $name, string $type, string $message): string
    {
        return sprintf(
            '    <testcase name="%s" classname="%s" assertions="0" time="0.000000">' . "\n"
            . '      <error message="%s" type="%s">%s</error>' . "\n"
            . '    </testcase>',
            $this->escape($name),
            $this->escape($className),
            $this->escape($this->firstLine($message)),
            $this->escape($type),
            $this->escape($message),
        );
    }

    private function firstLine(string $text): string
    {
        return explode("\n", $text, 2)[0];
    }

    private function escape(string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // Strip XML 1.0 illegal control characters and non-characters while keeping tab, LF, CR.
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFE}\x{FFFF}]/u', '', $escaped);

        return $cleaned ?? $escaped;
    }
}
