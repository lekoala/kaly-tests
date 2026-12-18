<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use function ord;
use function sprintf;
use function strlen;

/** @internal */
final class VisibleText
{
    /**
     * Makes C0 control characters and DEL visible in human-readable output.
     *
     * Machine-readable reports keep the original strings. Terminal output is
     * not a control channel for test data, so escape and erase sequences are
     * rendered as text instead of being executed by the terminal.
     */
    public static function of(string $value): string
    {
        $visible = '';
        $length = strlen($value);

        for ($index = 0; $index < $length; $index++) {
            $code = ord($value[$index]);
            $visible .= $code < 32 || $code === 127
                ? sprintf('\\u{%04X}', $code)
                : $value[$index];
        }

        return $visible;
    }
}
