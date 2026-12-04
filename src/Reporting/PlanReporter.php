<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use Kaly\Tests\Planning\PlanningResult;

use function count;
use function implode;

/** @internal */
final class PlanReporter
{
    /**
     * @param array<string, array{id: string, title: string}|null>|null $catalogMetadata
     */
    public function report(PlanningResult $planning, ?array $catalogMetadata = null): string
    {
        $lines = [];

        foreach ($planning->errors as $error) {
            $lines[] = 'PLAN ERROR ' . $error['id'] . ': ' . $error['message'];
        }

        foreach ($planning->plans as $plan) {
            $lines[] = $plan->id;
            $lines[] = '  file: ' . $plan->file;
            $catalog = $catalogMetadata[$plan->id] ?? null;

            if ($catalog !== null) {
                $lines[] = '  catalog: ' . $catalog['id'] . ' — ' . $catalog['title'];
            }

            $tags = $plan->tags();

            if ($tags !== []) {
                $lines[] = '  tags: ' . implode(', ', $tags);
            }

            $resources = $plan->cases[0]->resourceIds ?? [];

            if ($resources !== []) {
                $lines[] = '  resources: ' . implode(', ', $resources);
            }

            if ($plan->skipReason !== null) {
                $lines[] = '  skip: ' . $plan->skipReason;
            }

            if (count($plan->cases) > 1 || ($plan->cases[0]->id ?? $plan->id) !== $plan->id) {
                foreach ($plan->cases as $case) {
                    $lines[] = '  - ' . $case->id;
                }
            }
        }

        if ($lines === []) {
            return "No tests selected.\n";
        }

        return implode("\n", $lines) . "\n";
    }
}
