<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

/** @internal */
final class TestResult
{
    /**
     * @param list<string> $resources
     * @param array{file: ?string, line: ?int}|null $definitionLocation
     * @param array{file: ?string, startLine: ?int, endLine: ?int}|null $callbackLocation
     */
    public function __construct(
        public readonly string $id,
        public readonly TestStatus $status,
        public readonly string $message = '',
        public readonly int $assertions = 0,
        public readonly float $durationMs = 0.0,
        public readonly float $acquisitionMs = 0.0,
        public readonly float $testMs = 0.0,
        public readonly float $cleanupMs = 0.0,
        public readonly array $resources = [],
        public readonly ?string $location = null,
        public readonly ?int $workerId = null,
        public readonly bool $evidenceReused = false,
        public readonly int $evidenceAssertions = 0,
        public readonly float $evidenceAvoidedMs = 0.0,
        public readonly ?string $evidenceSource = null,
        public readonly ?string $evidenceCommit = null,
        public readonly ?string $evidenceProducer = null,
        public readonly ?array $definitionLocation = null,
        public readonly ?array $callbackLocation = null,
        public readonly ?string $validationDatasetHash = null,
        public readonly ?string $validationEnvironmentBefore = null,
        public readonly ?string $validationEnvironmentAfter = null,
        public readonly ?string $failureKind = null,
    ) {}
}
