<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use function count;

/** @internal Experimental implementation, not part of the public engine surface. */
final class ProofReport
{
    /** @param list<ProofResult> $results */
    public function __construct(
        public readonly ProofEvidence $baseline,
        public readonly ?ProofEvidence $finalBaseline,
        public readonly bool $restorationVerified,
        public readonly array $results,
        public readonly bool $mechanicsValid,
    ) {}

    public function countWithStatus(string $status): int
    {
        $total = 0;

        foreach ($this->results as $result) {
            if ($result->status === $status) {
                $total++;
            }
        }

        return $total;
    }

    public function total(): int
    {
        return count($this->results);
    }
}
