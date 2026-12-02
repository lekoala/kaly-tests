<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

/** @internal */
final class EvidenceDocument
{
    /** @param array<string, array<string, array{assertions: int, provenance: array{commit: string, producer: string}}>> $cases */
    public function __construct(
        public readonly string $commit,
        public readonly array $cases,
        public readonly ?string $warning,
        public readonly ?string $producer = null,
    ) {}
}
