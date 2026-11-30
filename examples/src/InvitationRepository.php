<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use function array_values;

final class InvitationRepository
{
    /** @var array<string, Invitation> */
    private array $invitations = [];

    /** @var array<string, true> */
    private array $accepted = [];

    public function save(Invitation $invitation): void
    {
        $this->invitations[$invitation->id] = $invitation;
    }

    public function find(string $id): ?Invitation
    {
        return $this->invitations[$id] ?? null;
    }

    /** @return list<Invitation> */
    public function all(): array
    {
        return array_values($this->invitations);
    }

    public function markAccepted(Invitation $invitation): void
    {
        $this->accepted[$invitation->id] = true;
    }

    public function isAccepted(Invitation $invitation): bool
    {
        return isset($this->accepted[$invitation->id]);
    }
}
