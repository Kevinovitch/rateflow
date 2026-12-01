<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserRepository;
use App\Infrastructure\Persistence\Doctrine\DoctrineUserRepository;
use App\Tests\Contract\UserRepositoryContractTest;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Contrat de UserRepository sur PostgreSQL, plus ce que seule une vraie base vérifie :
 * relecture après vidage du gestionnaire d'entités, contrainte unique sur l'adresse.
 *
 * Le contrat étend TestCase : les services viennent de KernelServices, et chaque test
 * s'exécute dans une transaction annulée à la fin.
 */
final class DoctrineUserRepositoryTest extends UserRepositoryContractTest
{
    protected function createRepository(): UserRepository
    {
        $this->connection()->beginTransaction();

        return KernelServices::get(DoctrineUserRepository::class);
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        KernelServices::shutdown();

        parent::tearDown();
    }

    public function testReadsBackEveryFieldFromTheDatabase(): void
    {
        $repository = $this->createRepository();
        $user = User::register(
            $repository->nextIdentity(),
            Email::fromString('alice@example.com'),
            HashedPassword::fromString('$2y$04$abcdefghijklmnopqrstuv'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
        $repository->save($user);
        $this->registry()->getManager()->clear();

        $found = $repository->ofId($user->id());

        self::assertNotNull($found);
        self::assertNotSame($user, $found);
        self::assertTrue($user->id()->equals($found->id()));
        self::assertSame('alice@example.com', $found->email()->toString());
        self::assertSame('$2y$04$abcdefghijklmnopqrstuv', $found->password()->toString());
        self::assertSame($user->createdAt()->getTimestamp(), $found->createdAt()->getTimestamp());
    }

    public function testUniqueConstraintRejectsDuplicateEmailEvenWithoutPriorCheck(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->registered($repository, 'alice@example.com'));
        // Inscription concurrente : l'utilisateur déjà enregistré n'est pas connu du gestionnaire
        $this->registry()->getManager()->clear();

        $this->expectException(EmailAlreadyUsed::class);
        $this->expectExceptionMessage('The email address "alice@example.com" is already used.');

        $repository->save($this->registered($repository, 'alice@example.com'));
    }

    public function testStoresNormalizedEmailUnderAUniqueIndex(): void
    {
        $repository = $this->createRepository();
        $user = $this->registered($repository, 'Alice@Example.COM');
        $repository->save($user);

        $connection = $this->connection();
        self::assertSame('alice@example.com', $connection->fetchOne('SELECT email FROM users WHERE id = ?', [$user->id()->toString()]));
        self::assertTrue((bool) $connection->fetchOne(
            "SELECT indisunique FROM pg_index WHERE indexrelid = 'users_email_unique'::regclass",
        ));
    }

    private function registered(UserRepository $repository, string $email): User
    {
        return User::register(
            $repository->nextIdentity(),
            Email::fromString($email),
            HashedPassword::fromString('hash'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
    }

    private function registry(): ManagerRegistry
    {
        return KernelServices::get(ManagerRegistry::class);
    }

    private function connection(): Connection
    {
        return KernelServices::get(Connection::class);
    }
}
