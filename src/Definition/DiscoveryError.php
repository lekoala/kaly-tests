<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use RuntimeException;

/** @internal Discovery is internal; the CLI reports these failures with exit 2. */
final class DiscoveryError extends RuntimeException {}
