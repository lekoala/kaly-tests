<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use Kaly\Tests\Execution\TestResult;

use function is_float;
use function is_int;

/** @internal */
final class CachedSuccess
{
    public function __construct(
        public readonly int $assertions,
        public readonly float $durationMs,
        public readonly float $testMs,
    ) {}

    public static function fromResult(TestResult $result): self
    {
        return new self($result->assertions, $result->durationMs, $result->testMs);
    }

    /** @return array{assertions: int, durationMs: float, testMs: float} */
    public function toArray(): array
    {
        return [
            'assertions' => $this->assertions,
            'durationMs' => $this->durationMs,
            'testMs' => $this->testMs,
        ];
    }

    /** @param array<array-key, mixed> $payload */
    public static function fromArray(array $payload): ?self
    {
        $assertions = $payload['assertions'] ?? null;
        $durationMs = $payload['durationMs'] ?? null;
        $testMs = $payload['testMs'] ?? null;

        if (!is_int($assertions) || $assertions < 0) {
            return null;
        }

        if ((!is_float($durationMs) && !is_int($durationMs)) || $durationMs < 0) {
            return null;
        }

        if ((!is_float($testMs) && !is_int($testMs)) || $testMs < 0) {
            return null;
        }

        return new self($assertions, (float) $durationMs, (float) $testMs);
    }
}
