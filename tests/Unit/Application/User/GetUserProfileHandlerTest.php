<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User;

use App\Application\User\GetUserProfile;
use App\Application\User\GetUserProfileHandler;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Tests\Double\InMemoryUserRepository;
use PHPUnit\Framework\TestCase;

final class GetUserProfileHandlerTest extends TestCase
{
    private InMemoryUserRepository $users;
    private GetUserProfileHandler $handler;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->handler = new GetUserProfileHandler($this->users);
    }

    public function testReturnsIdAndEmailWithoutPasswordHash(): void
    {
        $user = User::register(
            $this->users->nextIdentity(),
            Email::fromString('alice@example.com'),
            HashedPassword::fromString('secret-hash'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
        $this->users->save($user);

        $profile = ($this->handler)(new GetUserProfile('Alice@Example.com'));

        self::assertNotNull($profile);
        self::assertSame($user->id()->toString(), $profile->id);
        self::assertSame('alice@example.com', $profile->email);
        self::assertSame(['id', 'email'], array_keys(get_object_vars($profile)));
    }

    public function testUnknownOrMalformedEmailHasNoProfile(): void
    {
        self::assertNull(($this->handler)(new GetUserProfile('bob@example.com')));
        self::assertNull(($this->handler)(new GetUserProfile('not-an-email')));
    }
}
