<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use function sprintf;

/** @internal */
final class VerificationStats
{
    public readonly VerificationCounters $counters;

    public readonly VerificationTiming $timing;

    public function __construct(public readonly bool $reuseDisabled)
    {
        $this->counters = new VerificationCounters();
        $this->timing = new VerificationTiming();
    }

    /** @return array<string, bool|int|float|string> */
    public function document(): array
    {
        return [
            'enabled' => true,
            'source' => 'git-notes',
            'reuseDisabled' => $this->reuseDisabled,
            'reused' => $this->counters->reused,
            'missingEvidence' => $this->counters->missing,
            'forced' => $this->counters->forced,
            'ineligible' => $this->counters->ineligible,
            'written' => $this->counters->written,
            'unstable' => $this->counters->unstable,
            'accesses' => $this->counters->reused + $this->counters->missing,
            'fingerprintMs' => $this->timing->fingerprintMs,
            'readMs' => $this->timing->readMs,
            'writeMs' => $this->timing->writeMs,
        ];
    }

    public function line(): string
    {
        return sprintf(
            'Verification: reused %d, missing evidence %d, forced %d, ineligible %d, written %d, unstable %d, fingerprint %.1f ms, read %.1f ms, write %.1f ms',
            $this->counters->reused,
            $this->counters->missing,
            $this->counters->forced,
            $this->counters->ineligible,
            $this->counters->written,
            $this->counters->unstable,
            $this->timing->fingerprintMs,
            $this->timing->readMs,
            $this->timing->writeMs,
        );
    }
}
