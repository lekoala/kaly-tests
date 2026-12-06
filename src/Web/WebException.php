<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use RuntimeException;

/**
 * A web navigation, document or form operation cannot be performed faithfully.
 */
final class WebException extends RuntimeException
{
}
