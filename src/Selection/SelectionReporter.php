<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Reporting\VisibleText;

use function array_map;
use function count;
use function implode;

/** @internal */
final class SelectionReporter
{
    public function report(Selection $selection): string
    {
        $lines = [];

        if ($selection->changes === []) {
            $lines[] = 'Changed: none';
        } else {
            $lines[] = 'Changed:';

            foreach ($selection->changes as $change) {
                $lines[] = '  ' . VisibleText::of($change->describe());
            }
        }

        if ($selection->fullRun) {
            $lines[] = '';
            $lines[] = 'Full run: yes (' . count($selection->files) . ' test files)';

            foreach ($selection->fullReasons as $reason) {
                $lines[] = '  - ' . VisibleText::of($reason);
            }
        } else {
            $lines[] = '';
            $lines[] = 'Selected: ' . count($selection->files) . ' test file(s)';

            foreach ($selection->files as $file) {
                $lines[] = '  ' . VisibleText::of($file);
            }

            if ($selection->reasons !== []) {
                $lines[] = '';
                $lines[] = 'Reasons:';

                foreach ($selection->reasons as $file => $reasons) {
                    $lines[] = '  ' . VisibleText::of($file) . ': ' . implode('; ', array_map(VisibleText::of(...), $reasons));
                }
            }
        }

        if ($selection->unclassified !== []) {
            $lines[] = '';
            $lines[] = 'Unclassified:';

            foreach ($selection->unclassified as $path) {
                $lines[] = '  ' . VisibleText::of($path);
            }
        }

        if ($selection->warnings !== []) {
            $lines[] = '';
            $lines[] = 'Warnings:';

            foreach ($selection->warnings as $warning) {
                $lines[] = '  ' . VisibleText::of($warning);
            }
        }

        return implode("\n", $lines) . "\n";
    }
}
