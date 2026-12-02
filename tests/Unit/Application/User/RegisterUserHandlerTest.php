<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\User;

use App\Application\User\RegisterUser;
use App\Application\User\RegisterUserHandler;
use App\Application\User\RegistrationRefusal;
use App\Application\User\RegistrationRefused;
use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\Exception\InvalidEmail;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;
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
            self::fail('Expected RegistrationRefused.');
        } catch (RegistrationRefused $exception) {
            self::assertSame(RegistrationRefusal::EmailAlreadyUsed, $exception->reason);
            self::assertSame('The email address "alice@example.com" is already used.', $exception->getMessage());
            self::assertInstanceOf(EmailAlreadyUsed::class, $exception->getPrevious());
        }

        self::assertSame([], $this->hasher->hashed);
        $user = $this->users->ofEmail(Email::fromString('alice@example.com'));
        self::assertNotNull($user);
        self::assertSame(FakePasswordHasher::PREFIX . strrev(self::PASSWORD), $user->password()->toString());
    }

    public function testRejectsMalformedEmail(): void
    {
        try {
            ($this->handler)(new RegisterUser('not-an-email', self::PASSWORD));
            self::fail('Expected RegistrationRefused.');
        } catch (RegistrationRefused $exception) {
            self::assertSame(RegistrationRefusal::InvalidEmail, $exception->reason);
            self::assertInstanceOf(InvalidEmail::class, $exception->getPrevious());
        }

        self::assertSame([], $this->hasher->hashed);
    }

    /**
     * Inscription simultanée : l'adresse était libre à la vérification, la contrainte d'unicité du
     * dépôt refuse l'enregistrement.
     */
    public function testRejectsEmailTakenBetweenCheckAndSave(): void
    {
        $users = new class ($this->users) implements UserRepository {
            public function __construct(private readonly UserRepository $inner) {}

            public function nextIdentity(): UserId
            {
                return $this->inner->nextIdentity();
            }

            public function save(User $user): void
            {
                throw EmailAlreadyUsed::byAnotherUser($user->email());
            }

            public function ofId(UserId $id): ?User
            {
                return $this->inner->ofId($id);
            }

            public function ofEmail(Email $email): ?User
            {
                return $this->inner->ofEmail($email);
            }

            public function existsByEmail(Email $email): bool
            {
                return false;
            }
        };
        $handler = new RegisterUserHandler($users, $this->hasher, new FrozenClock($this->now));

        try {
            $handler(new RegisterUser('alice@example.com', self::PASSWORD));
            self::fail('Expected RegistrationRefused.');
        } catch (RegistrationRefused $exception) {
            self::assertSame(RegistrationRefusal::EmailAlreadyUsed, $exception->reason);
        }
    }
}
