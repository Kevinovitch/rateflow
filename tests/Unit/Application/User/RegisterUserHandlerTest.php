<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User;

use App\Application\User\RegisterUser;
use App\Application\User\RegisterUserHandler;
use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\Exception\InvalidEmail;
use App\Tests\Double\FakePasswordHasher;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\InMemoryUserRepository;
use PHPUnit\Framework\TestCase;

final class RegisterUserHandlerTest extends TestCase
{
    private const string PASSWORD = 'correct-Horse-battery-42';

    private InMemoryUserRepository $users;
    private FakePasswordHasher $hasher;
    private \DateTimeImmutable $now;
    private RegisterUserHandler $handler;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->hasher = new FakePasswordHasher();
        $this->now = new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC'));
        $this->handler = new RegisterUserHandler($this->users, $this->hasher, new FrozenClock($this->now));
    }

    public function testRegistersUserWithHashedPassword(): void
    {
        $id = ($this->handler)(new RegisterUser(' Alice@Example.com ', self::PASSWORD));

        $user = $this->users->ofId($id);
        self::assertNotNull($user);
        self::assertSame('alice@example.com', $user->email()->toString());
        self::assertSame([self::PASSWORD], $this->hasher->hashed);
        self::assertSame(FakePasswordHasher::PREFIX . strrev(self::PASSWORD), $user->password()->toString());
        self::assertStringNotContainsString(self::PASSWORD, $user->password()->toString());
        self::assertSame($this->now, $user->createdAt());
    }

    public function testEachRegistrationGetsItsOwnId(): void
    {
        $alice = ($this->handler)(new RegisterUser('alice@example.com', self::PASSWORD));
        $bob = ($this->handler)(new RegisterUser('bob@example.com', self::PASSWORD));

        self::assertFalse($alice->equals($bob));
    }

    public function testRejectsAlreadyUsedEmailWithoutHashing(): void
    {
        ($this->handler)(new RegisterUser('alice@example.com', self::PASSWORD));
        $this->hasher->hashed = [];

        try {
            ($this->handler)(new RegisterUser('ALICE@example.com', 'another-Password-99'));
            self::fail('Expected EmailAlreadyUsed.');
        } catch (EmailAlreadyUsed $exception) {
            self::assertSame('The email address "alice@example.com" is already used.', $exception->getMessage());
        }

        self::assertSame([], $this->hasher->hashed);
        $user = $this->users->ofEmail(Email::fromString('alice@example.com'));
        self::assertNotNull($user);
        self::assertSame(FakePasswordHasher::PREFIX . strrev(self::PASSWORD), $user->password()->toString());
    }

    public function testRejectsMalformedEmail(): void
    {
        $this->expectException(InvalidEmail::class);

        try {
            ($this->handler)(new RegisterUser('not-an-email', self::PASSWORD));
        } finally {
            self::assertSame([], $this->hasher->hashed);
        }
    }
}
