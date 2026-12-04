<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

/** @internal Experimental implementation, not part of the public engine surface. */
final class ProofEvidence
{
    public function __construct(
        public readonly int $exitCode,
        public readonly int $testCount,
        public readonly bool $passed,
        public readonly ?string $structuralError,
        public readonly ?string $witnessId,
        public readonly ?string $witnessMessage,
        public readonly ?string $detail,
    ) {}

    /** @return array<string, mixed> */
    public function document(): array
    {
        return [
            'exitCode' => $this->exitCode,
            'testCount' => $this->testCount,
            'passed' => $this->passed,
            'structuralError' => $this->structuralError,
            'witness' => $this->witnessId === null ? null : [
                'id' => $this->witnessId,
                'message' => $this->witnessMessage,
            ],
        ];
    }
}
