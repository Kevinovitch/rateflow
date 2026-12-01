<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Infrastructure\Security\SecurityUser;
use PHPUnit\Framework\TestCase;

final class SecurityUserTest extends TestCase
{
    private const string HASH = '$argon2id$v=19$m=10,t=3,p=1$c2FsdHNhbHQ$aGFzaGhhc2g';

    public function testExposesDomainUserToSymfonySecurity(): void
    {
        $user = $this->user();
        $securityUser = new SecurityUser($user);

        self::assertSame($user, $securityUser->user());
        self::assertSame('alice@example.com', $securityUser->getUserIdentifier());
        self::assertSame(self::HASH, $securityUser->getPassword());
        self::assertSame([SecurityUser::ROLE_USER], $securityUser->getRoles());
    }

    public function testEraseCredentialsKeepsTheHash(): void
    {
        $securityUser = new SecurityUser($this->user());

        // Rien en clair à effacer : l'empreinte reste nécessaire au hasher
        (static fn(SecurityUser $user) => $user->eraseCredentials())($securityUser);

        self::assertSame(self::HASH, $securityUser->getPassword());
    }

    private function user(): User
    {
        return User::register(
            UserId::fromString('0193a0b4-7c1e-7d2a-9f3b-4c5d6e7f8a9b'),
            Email::fromString('Alice@Example.com'),
            HashedPassword::fromString(self::HASH),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
    }
}
