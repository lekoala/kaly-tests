<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

/** @internal */
final class CacheLookup
{
    public function __construct(
        public readonly ?CachedSuccess $hit,
        public readonly bool $corrupt = false,
    ) {}
}
