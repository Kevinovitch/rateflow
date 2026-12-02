<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Favorite\FavoritePairRepository;
use App\Domain\User\UserId;
use App\Infrastructure\Persistence\Doctrine\DoctrineFavoritePairRepository;
use App\Tests\Contract\FavoritePairRepositoryContractTest;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Contrat de FavoritePairRepository sur PostgreSQL, plus ce que seule une vraie base vérifie :
 * relecture après vidage du gestionnaire d'entités, contrainte d'unicité (user_id, source_currency,
 * target_currency) et sa traduction en FavoritePairAlreadyAdded.
 *
 * Le contrat étend TestCase : les services viennent de KernelServices, et chaque test
 * s'exécute dans une transaction annulée à la fin.
 */
final class DoctrineFavoritePairRepositoryTest extends FavoritePairRepositoryContractTest
{
    private const string UNIQUE_CONSTRAINT = 'favorite_pairs_user_source_target_unique';

    protected function createRepository(): FavoritePairRepository
    {
        $this->connection()->beginTransaction();

        return KernelServices::get(DoctrineFavoritePairRepository::class);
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

    public function testIsTheAdapterOfThePort(): void
    {
        self::assertInstanceOf(DoctrineFavoritePairRepository::class, KernelServices::get(FavoritePairRepository::class));
    }

    public function testReadsBackEveryFieldFromTheDatabase(): void
    {
        $repository = $this->createRepository();
        $pair = $this->pair($repository, self::ALICE, 'EUR', 'USD');
        $repository->add($pair);
        $this->registry()->getManager()->clear();

        $found = $repository->ofUser(UserId::fromString(self::ALICE));

        self::assertCount(1, $found);
        self::assertNotSame($pair, $found[0]);
        self::assertTrue($pair->id()->equals($found[0]->id()));
        self::assertTrue($pair->userId()->equals($found[0]->userId()));
        self::assertSame('EUR', $found[0]->source()->code());
        self::assertSame('USD', $found[0]->target()->code());
    }

    /**
     * Requêtes simultanées : la paire déjà ajoutée n'est pas connue du gestionnaire d'entités, seule
     * la contrainte d'unicité la refuse.
     */
    public function testUniqueConstraintRejectsDuplicatePairEvenWhenUnknownToTheEntityManager(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
        $this->registry()->getManager()->clear();

        try {
            $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
            self::fail('Expected FavoritePairAlreadyAdded.');
        } catch (FavoritePairAlreadyAdded $exception) {
            self::assertSame('The pair EUR → USD is already in your favorites.', $exception->getMessage());
            $previous = $exception->getPrevious();
            self::assertInstanceOf(UniqueConstraintViolationException::class, $previous);
            self::assertStringContainsString(self::UNIQUE_CONSTRAINT, $previous->getMessage());
        }

        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*)::int FROM favorite_pairs WHERE user_id = ?', [self::ALICE]));
    }

    public function testDatabaseRefusesADuplicateRowWrittenWithoutTheRepository(): void
    {
        $connection = $this->connection();
        $this->createRepository();
        $insert = "INSERT INTO favorite_pairs (id, user_id, source_currency, target_currency) VALUES (?, ?, 'EUR', 'USD')";
        $connection->executeStatement($insert, ['0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e9f', self::ALICE]);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage(self::UNIQUE_CONSTRAINT);

        $connection->executeStatement($insert, ['0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e90', self::ALICE]);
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
