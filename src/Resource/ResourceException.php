<?php

declare(strict_types=1);

namespace Kaly\Tests\Resource;

use Closure;
use RuntimeException;

use function array_keys;
use function sprintf;
use function strtolower;
use function trim;

final class ResourceException extends RuntimeException {}
