<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use function array_values;

/** @internal Selection result, consumed by the CLI and the reporters. */
final class Selection
{
    /**
     * @param list<string> $files
     * @param list<Change> $changes
     * @param array<string, list<string>> $reasons
     * @param list<string> $fullReasons
     * @param list<string> $warnings
     * @param list<string> $unclassified
     * @param string|null $emptyReason Stable token explaining an empty selection
     */
    public function __construct(
        public readonly array $files,
        public readonly array $changes,
        public readonly array $reasons,
        public readonly bool $fullRun,
        public readonly array $fullReasons,
        public readonly array $warnings,
        public readonly array $unclassified,
        public readonly ?string $emptyReason = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    /** @return list<string> */
    public function files(): array
    {
        return array_values($this->files);
    }
}
