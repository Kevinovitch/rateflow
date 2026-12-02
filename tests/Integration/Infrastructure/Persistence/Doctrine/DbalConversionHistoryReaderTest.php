<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine;

use App\Application\History\ConversionHistoryFilter;
use App\Application\History\ConversionHistoryReader;
use App\Application\History\ConversionView;
use App\Domain\User\UserId;
use App\Infrastructure\Persistence\Doctrine\DbalConversionHistoryReader;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Lecture de l'historique sur PostgreSQL (RFL-16) : tri et ordre stable, chaque filtre et ses bornes,
 * comptage, isolation des utilisateurs, précision des NUMERIC conservée, index utilisé.
 *
 * Les lignes sont insérées en SQL dans une transaction annulée à la fin de chaque test.
 */
final class DbalConversionHistoryReaderTest extends KernelTestCase
{
    private const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';
    private const string BOB = '6a1c2b3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

    private ConversionHistoryReader $reader;

    protected function setUp(): void
    {
        $this->connection()->beginTransaction();
        $this->reader = self::getContainer()->get(ConversionHistoryReader::class);
    }

    protected function tearDown(): void
    {
        $connection = $this->connection();
        while ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testPortIsWiredToTheDbalReader(): void
    {
        self::assertInstanceOf(DbalConversionHistoryReader::class, $this->reader);
    }

    public function testMostRecentFirstThenIdDescendingWithinTheSameSecond(): void
    {
        $this->insert('00000000-0000-7000-8000-000000000001', self::ALICE, '2026-11-20 10:00:00+00');
        $this->insert('00000000-0000-7000-8000-000000000003', self::ALICE, '2026-11-20 11:00:00+00');
        $this->insert('00000000-0000-7000-8000-000000000002', self::ALICE, '2026-11-20 11:00:00+00');
        $this->insert('00000000-0000-7000-8000-000000000004', self::ALICE, '2026-11-20 11:00:00+00');
        $this->insert('00000000-0000-7000-8000-000000000005', self::ALICE, '2026-11-19 23:00:00+00');

        $slice = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE)), 0, 10);

        self::assertSame(
            [
                '00000000-0000-7000-8000-000000000004',
                '00000000-0000-7000-8000-000000000003',
                '00000000-0000-7000-8000-000000000002',
                '00000000-0000-7000-8000-000000000001',
                '00000000-0000-7000-8000-000000000005',
            ],
            self::ids($slice->conversions),
        );
        self::assertSame(5, $slice->total);
    }

    public function testPagesFollowEachOtherWithoutGapNorDuplicateEvenWithinTheSameSecond(): void
    {
        // 7 conversions dans la même seconde, 3 autres avant
        for ($i = 1; $i <= 10; ++$i) {
            $this->insert(sprintf('00000000-0000-7000-8000-%012d', $i), self::ALICE, $i <= 7 ? '2026-11-20 12:00:00+00' : sprintf('2026-11-20 11:0%d:00+00', $i - 7));
        }
        $filter = new ConversionHistoryFilter(self::user(self::ALICE));

        $all = self::ids($this->reader->read($filter, 0, 10)->conversions);
        $pages = [];
        foreach ([0, 3, 6, 9] as $offset) {
            $slice = $this->reader->read($filter, $offset, 3);
            self::assertSame(10, $slice->total);
            $pages = [...$pages, ...self::ids($slice->conversions)];
        }

        self::assertSame($all, $pages);
        self::assertCount(10, array_unique($pages));
        // Relire donne le même ordre
        self::assertSame($all, self::ids($this->reader->read($filter, 0, 10)->conversions));
    }

    public function testOffsetBeyondTheLastConversionGivesNothingButKeepsTheTotal(): void
    {
        $this->insert(null, self::ALICE, '2026-11-20 10:00:00+00');
        $this->insert(null, self::ALICE, '2026-11-20 11:00:00+00');

        $slice = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE)), 30, 30);

        self::assertSame([], $slice->conversions);
        self::assertSame(2, $slice->total);
    }

    public function testTotalCountsEveryMatchingConversionWhateverTheLimit(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            $this->insert(null, self::ALICE, sprintf('2026-11-20 10:%02d:00+00', $i), source: 0 === $i % 3 ? 'USD' : 'EUR');
        }

        $slice = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE), source: 'EUR'), 2, 5);

        self::assertCount(5, $slice->conversions);
        self::assertSame(8, $slice->total);
    }

    public function testOtherUsersConversionsAreNeitherReadNorCounted(): void
    {
        $this->insert('00000000-0000-7000-8000-00000000000b', self::BOB, '2026-11-20 10:00:00+00');
        $this->insert('00000000-0000-7000-8000-00000000000a', self::ALICE, '2026-11-20 09:00:00+00');
        $this->insert('00000000-0000-7000-8000-00000000000c', self::BOB, '2026-11-20 08:00:00+00');

        $slice = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE)), 0, 10);
        self::assertSame(['00000000-0000-7000-8000-00000000000a'], self::ids($slice->conversions));
        self::assertSame(1, $slice->total);

        $nobody = $this->reader->read(new ConversionHistoryFilter(UserId::fromString('9f9f9f9f-9f9f-4f9f-9f9f-9f9f9f9f9f9f')), 0, 10);
        self::assertSame([], $nobody->conversions);
        self::assertSame(0, $nobody->total);
    }

    public function testFiltersOnSourceAndOnTargetByExactCode(): void
    {
        $this->insert('00000000-0000-7000-8000-000000000001', self::ALICE, '2026-11-20 10:00:00+00', source: 'EUR', target: 'USD');
        $this->insert('00000000-0000-7000-8000-000000000002', self::ALICE, '2026-11-20 11:00:00+00', source: 'EUR', convertedAmount: '16234', target: 'JPY');
        $this->insert('00000000-0000-7000-8000-000000000003', self::ALICE, '2026-11-20 12:00:00+00', source: 'USD', convertedAmount: '16234', target: 'JPY');
        $alice = self::user(self::ALICE);

        self::assertSame(
            ['00000000-0000-7000-8000-000000000002', '00000000-0000-7000-8000-000000000001'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, source: 'EUR'), 0, 10)->conversions),
        );
        self::assertSame(
            ['00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000002'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, target: 'JPY'), 0, 10)->conversions),
        );
        self::assertSame(
            ['00000000-0000-7000-8000-000000000002'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, source: 'EUR', target: 'JPY'), 0, 10)->conversions),
        );
        // Code inconnu, en minuscules ou trop long : comparé tel quel, il ne retient rien
        foreach (['XYZ', 'eur', 'EURO', ''] as $code) {
            $slice = $this->reader->read(new ConversionHistoryFilter($alice, source: $code), 0, 10);
            self::assertSame([], $slice->conversions, $code);
            self::assertSame(0, $slice->total);
        }
    }

    public function testInstantBoundsAreFromIncludedAndBeforeExcluded(): void
    {
        $this->insert('00000000-0000-7000-8000-000000000001', self::ALICE, '2026-10-31 22:59:59+00');
        $this->insert('00000000-0000-7000-8000-000000000002', self::ALICE, '2026-10-31 23:00:00+00');
        $this->insert('00000000-0000-7000-8000-000000000003', self::ALICE, '2026-11-15 22:59:59+00');
        $this->insert('00000000-0000-7000-8000-000000000004', self::ALICE, '2026-11-15 23:00:00+00');
        $alice = self::user(self::ALICE);
        // Bornes données dans un autre fuseau que UTC : seul l'instant compte
        $paris = new \DateTimeZone('Europe/Paris');
        $from = new \DateTimeImmutable('2026-11-01 00:00:00', $paris);
        $before = new \DateTimeImmutable('2026-11-16 00:00:00', $paris);

        self::assertSame(
            ['00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000002'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, performedFrom: $from, performedBefore: $before), 0, 10)->conversions),
        );
        self::assertSame(
            ['00000000-0000-7000-8000-000000000004', '00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000002'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, performedFrom: $from), 0, 10)->conversions),
        );
        self::assertSame(
            ['00000000-0000-7000-8000-000000000003', '00000000-0000-7000-8000-000000000002', '00000000-0000-7000-8000-000000000001'],
            self::ids($this->reader->read(new ConversionHistoryFilter($alice, performedBefore: $before), 0, 10)->conversions),
        );
        self::assertSame(3, $this->reader->read(new ConversionHistoryFilter($alice, performedBefore: $before), 0, 1)->total);
    }

    public function testAmountsAndRateAreReadExactlyWithoutFloat(): void
    {
        // Plus de 15 chiffres significatifs : un float les perdrait
        $this->insert('00000000-0000-7000-8000-000000000001', self::ALICE, '2026-11-20 10:00:00+00', '123456789012345.67', 'EUR', '133950616078394.95', 'USD', '1.085000000001', '2026-11-19');
        // Devise sans décimale et devise à 3 décimales, taux à 12 décimales
        $this->insert('00000000-0000-7000-8000-000000000002', self::ALICE, '2026-11-20 09:00:00+00', '1000000', 'JPY', '2462.215', 'BHD', '0.002462215123', '2026-11-18');
        // Deux devises identiques : taux 1
        $this->insert('00000000-0000-7000-8000-000000000003', self::ALICE, '2026-11-20 08:00:00+00', '0.10', 'EUR', '0.10', 'EUR', '1', '2026-11-20');

        $views = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE)), 0, 10)->conversions;

        self::assertEquals(
            [
                new ConversionView('00000000-0000-7000-8000-000000000001', '123456789012345.67', 'EUR', '133950616078394.95', 'USD', '1.085000000001', '2026-11-19', '2026-11-20T10:00:00+00:00'),
                new ConversionView('00000000-0000-7000-8000-000000000002', '1000000', 'JPY', '2462.215', 'BHD', '0.002462215123', '2026-11-18', '2026-11-20T09:00:00+00:00'),
                new ConversionView('00000000-0000-7000-8000-000000000003', '0.10', 'EUR', '0.10', 'EUR', '1', '2026-11-20', '2026-11-20T08:00:00+00:00'),
            ],
            $views,
        );
    }

    public function testInstantIsRenderedInUtcWhateverTheSessionTimeZone(): void
    {
        $this->insert(null, self::ALICE, '2026-11-15 23:30:00+01');
        $this->connection()->executeStatement("SET LOCAL TIME ZONE 'Pacific/Auckland'");

        $views = $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE)), 0, 10)->conversions;

        self::assertSame('2026-11-15T22:30:00+00:00', $views[0]->performedAt);
    }

    public function testReadsThroughTheUserHistoryIndex(): void
    {
        $this->insert(null, self::ALICE, '2026-11-20 10:00:00+00');
        $this->insert(null, self::BOB, '2026-11-20 10:00:00+00');
        // Table minuscule : sans cela, PostgreSQL la parcourrait entière, index ou pas
        $this->connection()->executeStatement('SET LOCAL enable_seqscan = off');
        $before = $this->indexScans();

        $this->reader->read(new ConversionHistoryFilter(self::user(self::ALICE), source: 'EUR', performedFrom: new \DateTimeImmutable('2026-11-01T00:00:00+00:00')), 0, 10);

        // Une lecture de l'index pour la page, une pour le total
        self::assertSame($before + 2, $this->indexScans());
    }

    private function indexScans(): int
    {
        $scans = $this->connection()->fetchOne(
            "SELECT pg_stat_get_xact_numscans('conversions_user_id_performed_at_idx'::regclass)",
        );
        self::assertIsInt($scans);

        return $scans;
    }

    private function insert(
        ?string $id,
        string $userId,
        string $performedAt,
        string $sourceAmount = '100',
        string $source = 'EUR',
        string $convertedAmount = '108.50',
        string $target = 'USD',
        string $rate = '1.085',
        string $rateDate = '2026-11-19',
    ): void {
        $this->connection()->insert('conversions', [
            'id' => $id ?? sprintf('00000000-0000-7000-8000-%012d', random_int(1, 999_999_999_999)),
            'user_id' => $userId,
            'source_amount' => $sourceAmount,
            'source_currency' => $source,
            'converted_amount' => $convertedAmount,
            'converted_currency' => $target,
            'rate' => $rate,
            'rate_date' => $rateDate,
            'performed_at' => $performedAt,
        ]);
    }

    /**
     * @param list<ConversionView> $views
     *
     * @return list<string>
     */
    private static function ids(array $views): array
    {
        return array_map(static fn(ConversionView $view): string => $view->id, $views);
    }

    private static function user(string $id): UserId
    {
        return UserId::fromString($id);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
