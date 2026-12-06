<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

/**
 * @internal
 */
final class WebClientState
{
    private int $revision = 0;

    public function invalidate(): void
    {
        $this->revision++;
    }

    public function revision(): int
    {
        return $this->revision;
    }
}
