<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\User\Email;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;

final class InMemoryUserRepository implements UserRepository
{
    /** @var array<string, User> indexés par identifiant */
    private array $users = [];

    public function nextIdentity(): UserId
    {
        return UserId::fromString(RandomUuid::v4());
    }

    public function save(User $user): void
    {
        $this->users[$user->id()->toString()] = $user;
    }

    public function ofId(UserId $id): ?User
    {
        return $this->users[$id->toString()] ?? null;
    }

    public function ofEmail(Email $email): ?User
    {
        foreach ($this->users as $user) {
            if ($user->email()->equals($email)) {
                return $user;
            }
        }

        return null;
    }
}
