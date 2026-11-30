<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\User\Email;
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
        return User::register($id, Email::fromString($email), $passwordHash);
    }

    private static function assertUserEquals(User $expected, ?User $actual): void
    {
        self::assertNotNull($actual);
        self::assertTrue($expected->id()->equals($actual->id()));
        self::assertTrue($expected->email()->equals($actual->email()));
        self::assertSame($expected->passwordHash(), $actual->passwordHash());
    }
}
