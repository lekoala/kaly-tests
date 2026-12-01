<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use function sprintf;

/** @internal */
final class CacheStats
{
    public readonly CacheCounters $counters;

    public readonly CacheTiming $timing;

    public function __construct(
        public readonly bool $refresh,
        public readonly bool $reuseDisabled,
    ) {
        $this->counters = new CacheCounters();
        $this->timing = new CacheTiming();
    }

    /** @return array<string, bool|int|float> */
    public function document(): array
    {
        return [
            'enabled' => true,
            'refresh' => $this->refresh,
            'reuseDisabled' => $this->reuseDisabled,
            'hits' => $this->counters->hits,
            'misses' => $this->counters->misses,
            'forced' => $this->counters->forced,
            'ineligible' => $this->counters->ineligible,
            'writes' => $this->counters->writes,
            'corrupt' => $this->counters->corrupt,
            'errors' => $this->counters->errors,
            'unstable' => $this->counters->unstable,
            'accesses' => $this->counters->hits + $this->counters->misses,
            'fingerprintMs' => $this->timing->fingerprintMs,
            'readMs' => $this->timing->readMs,
            'writeMs' => $this->timing->writeMs,
            'avoidedMs' => $this->timing->avoidedMs,
        ];
    }

    public function line(): string
    {
        return sprintf(
            'Cache: hits %d, misses %d, forced %d, ineligible %d, writes %d, corrupt %d, errors %d, unstable %d, fingerprint %.1f ms, read %.1f ms, write %.1f ms, avoided %.1f ms',
            $this->counters->hits,
            $this->counters->misses,
            $this->counters->forced,
            $this->counters->ineligible,
            $this->counters->writes,
            $this->counters->corrupt,
            $this->counters->errors,
            $this->counters->unstable,
            $this->timing->fingerprintMs,
            $this->timing->readMs,
            $this->timing->writeMs,
            $this->timing->avoidedMs,
        );
    }
}
