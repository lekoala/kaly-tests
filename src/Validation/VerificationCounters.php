<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

/** @internal */
final class VerificationCounters
{
    public int $reused = 0;

    public int $missing = 0;

    public int $forced = 0;

    public int $ineligible = 0;

    public int $written = 0;

    public int $unstable = 0;
}
