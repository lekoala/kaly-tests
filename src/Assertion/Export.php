<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use function get_debug_type;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function json_encode;
use function spl_object_id;
use function strlen;
use function substr;
use function var_export;

use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Short, stable representation of a value in assertion messages.
 *
 * @internal
 */
final class Export
{
    private const MAX_LENGTH = 120;

    public static function value(mixed $value): string
    {
        if (is_string($value)) {
            return self::shorten("'" . $value . "'");
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return var_export($value, true);
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            if ($encoded !== false) {
                return self::shorten($encoded);
            }
        }

        if (is_object($value)) {
            return get_debug_type($value) . '#' . spl_object_id($value);
        }

        return get_debug_type($value);
    }

    private static function shorten(string $value): string
    {
        if (strlen($value) <= self::MAX_LENGTH) {
            return $value;
        }

        return substr($value, 0, self::MAX_LENGTH - 3) . '...';
    }
}
