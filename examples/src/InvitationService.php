<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

use function array_filter;
use function array_values;
use function count;

final class InvitationService
{
    public function __construct(
        private readonly InvitationRepository $repository,
        private readonly ClockInterface $clock,
    ) {}

    public function create(string $email, ?DateTimeImmutable $expiresAt = null): Invitation
    {
        $invitation = new Invitation(
            'inv-' . (count($this->repository->all()) + 1),
            $email,
            $expiresAt ?? $this->clock->now()->modify('+7 days'),
        );
        $this->repository->save($invitation);

        return $invitation;
    }

    public function accept(string $id): bool
    {
        $invitation = $this->repository->find($id);

        if ($invitation === null
            || $invitation->isExpiredAt($this->clock->now())
            || $this->repository->isAccepted($invitation)
        ) {
            return false;
        }

        $this->repository->markAccepted($invitation);

        return true;
    }

    /** @return list<Invitation> */
    public function findExpired(): array
    {
        return array_values(array_filter(
            $this->repository->all(),
            fn (Invitation $invitation): bool => $invitation->isExpiredAt($this->clock->now()),
        ));
    }

    /** @return list<Invitation> */
    public function all(): array
    {
        return $this->repository->all();
    }
}
