<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Selection\Change;
use Kaly\Tests\Selection\Selection;

use function array_map;

/** @internal Shared selection representation, used by run and plan documents. */
final class SelectionDocument
{
    /** @return array<string, mixed>|null */
    public static function from(?Selection $selection): ?array
    {
        if ($selection === null) {
            return null;
        }

        return [
            'fullRun' => $selection->fullRun,
            'changed' => array_map(static fn (Change $change): array => [
                'status' => $change->status,
                'path' => $change->path,
                'oldPath' => $change->oldPath,
            ], $selection->changes),
            'files' => $selection->files,
            'reasons' => $selection->reasons,
            'fullReasons' => $selection->fullReasons,
            'warnings' => $selection->warnings,
            'unclassified' => $selection->unclassified,
        ];
    }
}
