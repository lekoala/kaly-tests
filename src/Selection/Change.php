<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use InvalidArgumentException;

use function in_array;
use function sprintf;

/** @internal Workspace change, consumed by the selector and the CLI. */
final class Change
{
    public const MODIFIED = 'modified';
    public const ADDED = 'added';
    public const DELETED = 'deleted';
    public const RENAMED = 'renamed';

    public function __construct(
        public readonly string $path,
        public readonly string $status,
        public readonly ?string $oldPath = null,
    ) {
        if (!in_array($status, [self::MODIFIED, self::ADDED, self::DELETED, self::RENAMED], true)) {
            throw new InvalidArgumentException('Unknown change status: ' . $status);
        }
    }

    public function label(): string
    {
        return match ($this->status) {
            self::ADDED => 'A',
            self::DELETED => 'D',
            self::RENAMED => 'R',
            default => 'M',
        };
    }

    public function describe(): string
    {
        if ($this->oldPath !== null) {
            return sprintf('%s %s -> %s', $this->label(), $this->oldPath, $this->path);
        }

        return $this->label() . ' ' . $this->path;
    }
}
