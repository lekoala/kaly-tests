<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use function sprintf;

/** @internal */
final class VerificationStats
{
    public readonly VerificationCounters $counters;

    public readonly VerificationTiming $timing;

    /** Machine-readable reason when reuse and production are conservatively disabled. */
    public ?string $disabledReason = null;

    /** Null when this invocation did not request manifest publication. */
    public ?bool $manifestPublished = null;

    public function __construct(public readonly bool $reuseDisabled)
    {
        $this->counters = new VerificationCounters();
        $this->timing = new VerificationTiming();
    }

    /** @return array<string, bool|int|float|string|null> */
    public function document(): array
    {
        return [
            'enabled' => true,
            'source' => 'git-notes',
            'reuseDisabled' => $this->reuseDisabled,
            'disabledReason' => $this->disabledReason,
            'manifestPublished' => $this->manifestPublished,
            'manifestStatus' => $this->manifestPublished === null
                ? 'not-requested'
                : ($this->manifestPublished ? 'written' : 'not-written'),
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
        $line = sprintf(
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

        if ($this->disabledReason !== null) {
            $line .= '; disabled: ' . $this->disabledReason;
        }

        return $line;
    }
}
