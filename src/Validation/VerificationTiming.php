<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

/** @internal */
final class VerificationTiming
{
    public float $fingerprintMs = 0.0;

    public float $readMs = 0.0;

    public float $writeMs = 0.0;

    public float $avoidedMs = 0.0;
}
