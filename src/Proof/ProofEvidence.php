<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

/** @internal Experimental implementation, not part of the public engine surface. */
final class ProofEvidence
{
    /**
     * @param array<string, string> $caseStatuses
     * @param array<string, ?string> $failureKinds
     * @param list<string> $executedFiles
     */
    public function __construct(
        public readonly int $exitCode,
        public readonly int $testCount,
        public readonly bool $passed,
        public readonly ?string $structuralError,
        public readonly ?string $witnessId,
        public readonly ?string $witnessMessage,
        public readonly ?string $detail,
        public readonly array $caseStatuses = [],
        public readonly array $failureKinds = [],
        public readonly array $executedFiles = [],
    ) {}

    /** @return array<string, mixed> */
    public function document(): array
    {
        return [
            'exitCode' => $this->exitCode,
            'testCount' => $this->testCount,
            'passed' => $this->passed,
            'structuralError' => $this->structuralError,
            'caseStatuses' => $this->caseStatuses,
            'witness' => $this->witnessId === null ? null : [
                'id' => $this->witnessId,
                'message' => $this->witnessMessage,
            ],
        ];
    }
}
