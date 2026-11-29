<?php

declare(strict_types=1);

namespace Kaly\Tests\Planning;

/** @internal */
final class CasePlan
{
    /**
     * @param list<ArgumentPlan> $arguments
     * @param list<string> $resourceIds
     * @param list<string> $tags
     */
    public function __construct(
        public readonly string $id,
        public readonly array $arguments,
        public readonly array $resourceIds,
        public readonly array $tags,
    ) {}
}
