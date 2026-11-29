<?php

declare(strict_types=1);

namespace Kaly\Tests\Planning;

/** @internal */
final class ArgumentPlan
{
    public function __construct(
        public readonly string $name,
        public readonly bool $isResource,
        public readonly mixed $value,
    ) {}
}
