<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

/**
 * Outcome of one run, used by the failure history to maintain its global marker.
 *
 * The marker represents execution completeness, not the verdict of individual
 * tests: those stay in the per-id failed list.
 *
 * @internal
 */
final class RunOutcome
{
    /**
     * @param list<string> $incompleteReasons Empty when every planned case
     *        produced a result and no worker lifecycle error occurred.
     * @param bool $successful Exit code 0 for this run.
     * @param bool $unrestricted The inventory is the configured inventory.
     * @param bool $filtered A filter, tag requirement or exclusion was applied.
     * @param bool $fullSelection The selection covered the whole inventory.
     */
    public function __construct(
        public readonly string $runId,
        public readonly array $incompleteReasons,
        public readonly bool $successful,
        public readonly bool $unrestricted,
        public readonly bool $filtered,
        public readonly bool $fullSelection,
    ) {}
}
