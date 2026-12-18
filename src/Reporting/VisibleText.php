<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use function ord;
use function preg_replace_callback;
use function sprintf;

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
        $visible = preg_replace_callback(
            '/[\x00-\x1F\x7F]/',
            static fn(array $matches): string => sprintf('\\u{%04X}', ord($matches[0][0])),
            $value,
        );

        return $visible ?? $value;
    }
}
