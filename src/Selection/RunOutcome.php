<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

/**
 * Outcome of one run, used by the failure history to maintain its global marker.
 *
 * The marker represents execution completeness, not the verdict of individual
 * tests: those stay in the per-id failed list. The caller decides whether the
 * run may clear the marker; the history only checks the marker generation.
 *
 * @internal
 */
final class RunOutcome
{
    /**
     * @param list<string> $incompleteReasons Empty when every planned case
     *        produced a result and no worker lifecycle error occurred.
     * @param bool $mayClear The run is complete, successful, unrestricted,
     *        unfiltered and covers the whole inventory.
     */
    public function __construct(
        public readonly string $runId,
        public readonly array $incompleteReasons,
        public readonly bool $mayClear,
    ) {}
}
