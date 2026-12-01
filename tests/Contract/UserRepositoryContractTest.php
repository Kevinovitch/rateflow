<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur de UserRepository (en mémoire, Doctrine...).
 *
 * Chaque adaptateur l'étend et ne fournit que createRepository(), qui renvoie un dépôt vide.
 */
abstract class UserRepositoryContractTest extends TestCase
{
    abstract protected function createRepository(): UserRepository;

    public function testFindsSavedUserById(): void
    {
        $repository = $this->createRepository();
        $user = $this->user($repository->nextIdentity(), 'alice@example.com');

        $repository->save($user);

        self::assertUserEquals($user, $repository->ofId($user->id()));
    }

    public function testFindsSavedUserByEmail(): void
    {
        $repository = $this->createRepository();
        $user = $this->user($repository->nextIdentity(), 'alice@example.com');

        $repository->save($user);

        self::assertUserEquals($user, $repository->ofEmail(Email::fromString(' Alice@Example.COM ')));
    }

    public function testReturnsNullForUnknownId(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->user($repository->nextIdentity(), 'alice@example.com'));

        self::assertNull($repository->ofId($repository->nextIdentity()));
    }

    public function testReturnsNullForUnknownEmail(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->user($repository->nextIdentity(), 'alice@example.com'));

        self::assertNull($repository->ofEmail(Email::fromString('bob@example.com')));
    }

    public function testSavingSameIdReplacesTheUser(): void
    {
        $repository = $this->createRepository();
        $id = $repository->nextIdentity();
        $repository->save($this->user($id, 'alice@example.com', 'first-hash'));

        $updated = $this->user($id, 'alice.new@example.com', 'second-hash');
        $repository->save($updated);

        self::assertUserEquals($updated, $repository->ofId($id));
        self::assertNull($repository->ofEmail(Email::fromString('alice@example.com')));
        self::assertUserEquals($updated, $repository->ofEmail(Email::fromString('alice.new@example.com')));
    }

    public function testSavingSameUserAgainIsAllowed(): void
    {
        $repository = $this->createRepository();
        $user = $this->user($repository->nextIdentity(), 'alice@example.com');
        $repository->save($user);

        $repository->save($user);

        self::assertUserEquals($user, $repository->ofId($user->id()));
    }

    public function testRejectsAnotherUserWithSameEmail(): void
    {
        $repository = $this->createRepository();
        $alice = $this->user($repository->nextIdentity(), 'alice@example.com');
        $repository->save($alice);

        try {
            $repository->save($this->user($repository->nextIdentity(), 'ALICE@example.com', 'other-hash'));
            self::fail('Expected EmailAlreadyUsed.');
        } catch (EmailAlreadyUsed $exception) {
            self::assertSame('The email address "alice@example.com" is already used.', $exception->getMessage());
        }

        self::assertUserEquals($alice, $repository->ofEmail(Email::fromString('alice@example.com')));
    }

    public function testRemainsUsableAfterRejectingAnEmail(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->user($repository->nextIdentity(), 'alice@example.com'));

        try {
            $repository->save($this->user($repository->nextIdentity(), 'alice@example.com'));
        } catch (EmailAlreadyUsed) {
        }

        $bob = $this->user($repository->nextIdentity(), 'bob@example.com');
        $repository->save($bob);

        self::assertUserEquals($bob, $repository->ofId($bob->id()));
    }

    public function testExistsByEmailIgnoresCase(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->user($repository->nextIdentity(), 'alice@example.com'));

        self::assertTrue($repository->existsByEmail(Email::fromString(' Alice@Example.COM ')));
        self::assertFalse($repository->existsByEmail(Email::fromString('bob@example.com')));
    }

    public function testNextIdentityIsUnique(): void
    {
        $repository = $this->createRepository();

        $ids = [];
        for ($i = 0; $i < 100; ++$i) {
            $ids[] = $repository->nextIdentity()->toString();
        }

        self::assertCount(100, array_unique($ids));
    }

    private function user(UserId $id, string $email, string $passwordHash = 'hash'): User
    {
        return User::register(
            $id,
            Email::fromString($email),
            HashedPassword::fromString($passwordHash),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
    }

    private static function assertUserEquals(User $expected, ?User $actual): void
    {
        self::assertNotNull($actual);
        self::assertTrue($expected->id()->equals($actual->id()));
        self::assertTrue($expected->email()->equals($actual->email()));
        self::assertSame($expected->password()->toString(), $actual->password()->toString());
        self::assertEquals($expected->createdAt(), $actual->createdAt());
    }
}
