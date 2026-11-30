<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use DateTimeImmutable;

final readonly class Invitation
{
    public function __construct(
        public string $id,
        public string $email,
        public DateTimeImmutable $expiresAt,
    ) {}

    public function isExpiredAt(DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }
}
