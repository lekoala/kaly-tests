<?php

declare(strict_types=1);

namespace Kaly\Tests\Planning;

use Kaly\Tests\Definition\TestDefinition;

/** @internal */
final class TestPlan
{
    /** @param list<CasePlan> $cases */
    public function __construct(
        public readonly string $id,
        public readonly string $file,
        public readonly TestDefinition $definition,
        public readonly array $cases,
        public readonly ?string $skipReason,
    ) {}

    /** @return list<string> */
    public function tags(): array
    {
        $tags = [];

        foreach ($this->cases as $case) {
            foreach ($case->tags as $tag) {
                $tags[$tag] = true;
            }
        }

        return array_keys($tags);
    }
}
