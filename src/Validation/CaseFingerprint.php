<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

/** @internal */
final class CaseFingerprint
{
    public function __construct(
        public readonly string $key,
        public readonly DefinitionFingerprint $definition,
        public readonly ?string $datasetHash = null,
    ) {}
}
