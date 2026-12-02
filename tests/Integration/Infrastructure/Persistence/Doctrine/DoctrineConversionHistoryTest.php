<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use App\Infrastructure\Persistence\Doctrine\DoctrineConversionHistory;
use App\Tests\Contract\ConversionHistoryContractTest;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Contrat de ConversionHistory sur PostgreSQL : chaque conversion est relue par Doctrine après vidage
 * du gestionnaire d'entités, donc depuis la base. Plus ce que seule une vraie base vérifie : valeurs
 * stockées en NUMERIC, relues en chaînes sans perte, index de lecture, gestionnaire réinitialisé après
 * un échec.
 *
 * Le contrat étend TestCase : les services viennent de KernelServices, et chaque test
 * s'exécute dans une transaction annulée à la fin.
 */
final class DoctrineConversionHistoryTest extends ConversionHistoryContractTest
{
    private const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';

    protected function createHistory(): ConversionHistory
    {
        $this->connection()->beginTransaction();

        return KernelServices::get(DoctrineConversionHistory::class);
    }

    protected function recorded(ConversionId $id): ?Conversion
    {
        $manager = $this->manager();
        $manager->clear();

        return $manager->find(Conversion::class, $id);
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

    public function testStoresExactDecimalsInNumericColumns(): void
    {
        $history = $this->createHistory();
        $id = $history->nextIdentity();
        $history->record(Conversion::performed(
            $id,
            UserId::fromString(self::ALICE),
            Money::of('1000000', Currency::of('IDR')),
            Money::of('16234', Currency::of('JPY')),
            '0.016234000001',
            new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-02 09:15:42', new \DateTimeZone('UTC')),
        ));

        // Valeurs relues en texte, sans passer par PHP ni float
        $row = $this->connection()->fetchAssociative(
            'SELECT user_id::text, source_amount::text, source_currency, converted_amount::text, converted_currency, rate::text, rate_date::text, performed_at AT TIME ZONE \'UTC\' AS performed_at_utc FROM conversions WHERE id = ?',
            [$id->toString()],
        );

        self::assertSame([
            'user_id' => self::ALICE,
            'source_amount' => '1000000.0000',
            'source_currency' => 'IDR',
            'converted_amount' => '16234.0000',
            'converted_currency' => 'JPY',
            'rate' => '0.016234000001',
            'rate_date' => '2026-12-01',
            'performed_at_utc' => '2026-12-02 09:15:42',
        ], $row);
    }

    public function testAmountsAndRateAreNumericColumnsNeverFloats(): void
    {
        $this->createHistory();

        $columns = $this->connection()->fetchAllKeyValue(
            "SELECT column_name, format_type(atttypid, atttypmod)
               FROM information_schema.columns
               JOIN pg_attribute ON attrelid = 'conversions'::regclass AND attname = column_name
              WHERE table_name = 'conversions' AND column_name IN ('source_amount', 'converted_amount', 'rate')
              ORDER BY column_name",
        );

        self::assertSame([
            'converted_amount' => 'numeric(19,4)',
            'rate' => 'numeric(24,12)',
            'source_amount' => 'numeric(19,4)',
        ], $columns);
    }

    public function testUserHistoryIndexIsMostRecentFirst(): void
    {
        $this->createHistory();

        self::assertSame(
            'CREATE INDEX conversions_user_id_performed_at_idx ON public.conversions USING btree (user_id, performed_at DESC)',
            $this->connection()->fetchOne("SELECT indexdef FROM pg_indexes WHERE indexname = 'conversions_user_id_performed_at_idx'"),
        );
    }

    public function testFailedRecordRethrowsAndLeavesAUsableHistory(): void
    {
        $history = $this->createHistory();
        $conversion = self::conversion($history->nextIdentity());
        $history->record($conversion);
        $this->manager()->clear();

        // Même identifiant : la clé primaire refuse la ligne, Doctrine ferme son gestionnaire
        try {
            $history->record(self::conversion($conversion->id()));
            self::fail('Recording the same identity twice should fail.');
        } catch (UniqueConstraintViolationException) {
        }

        // Gestionnaire réinitialisé : un enregistrement suivant aboutit
        $next = self::conversion($history->nextIdentity());
        $history->record($next);
        self::assertNotNull($this->recorded($next->id()));
    }

    private static function conversion(ConversionId $id): Conversion
    {
        return Conversion::performed(
            $id,
            UserId::fromString(self::ALICE),
            Money::of('100', Currency::of('EUR')),
            Money::of('108.50', Currency::of('USD')),
            '1.085',
            new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-02 09:15:42', new \DateTimeZone('UTC')),
        );
    }

    private function manager(): EntityManagerInterface
    {
        $manager = KernelServices::get(ManagerRegistry::class)->getManagerForClass(Conversion::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    private function connection(): Connection
    {
        return KernelServices::get(Connection::class);
    }
}
