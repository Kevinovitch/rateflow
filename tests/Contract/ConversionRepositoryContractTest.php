<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionId;
use App\Domain\Conversion\ConversionRepository;
use App\Domain\Money\Currency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur de ConversionRepository (en mémoire, Doctrine...).
 *
 * Chaque adaptateur l'étend et ne fournit que createRepository(), qui renvoie un dépôt vide.
 */
abstract class ConversionRepositoryContractTest extends TestCase
{
    private const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';
    private const string BOB = '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37';

    abstract protected function createRepository(): ConversionRepository;

    public function testFindsSavedConversionsOfUser(): void
    {
        $repository = $this->createRepository();
        $conversion = $this->conversion($repository->nextIdentity(), self::ALICE, '2026-11-27 10:00:00');

        $repository->save($conversion);

        $found = $repository->ofUser(UserId::fromString(self::ALICE));
        self::assertCount(1, $found);
        self::assertConversionEquals($conversion, $found[0]);
    }

    public function testReturnsEmptyListForUserWithoutConversion(): void
    {
        $repository = $this->createRepository();
        $repository->save($this->conversion($repository->nextIdentity(), self::ALICE, '2026-11-27 10:00:00'));

        self::assertSame([], $repository->ofUser(UserId::fromString(self::BOB)));
    }

    public function testListsOnlyConversionsOfGivenUserMostRecentFirst(): void
    {
        $repository = $this->createRepository();
        $oldest = $this->conversion($repository->nextIdentity(), self::ALICE, '2026-11-25 09:00:00');
        $newest = $this->conversion($repository->nextIdentity(), self::ALICE, '2026-11-27 18:30:00');
        $middle = $this->conversion($repository->nextIdentity(), self::ALICE, '2026-11-26 12:00:00');
        $repository->save($oldest);
        $repository->save($this->conversion($repository->nextIdentity(), self::BOB, '2026-11-26 15:00:00'));
        $repository->save($newest);
        $repository->save($middle);

        $found = $repository->ofUser(UserId::fromString(self::ALICE));

        self::assertCount(3, $found);
        self::assertConversionEquals($newest, $found[0]);
        self::assertConversionEquals($middle, $found[1]);
        self::assertConversionEquals($oldest, $found[2]);
    }

    public function testSavingSameIdReplacesTheConversion(): void
    {
        $repository = $this->createRepository();
        $id = $repository->nextIdentity();
        $repository->save($this->conversion($id, self::ALICE, '2026-11-27 10:00:00', '100.00'));

        $updated = $this->conversion($id, self::ALICE, '2026-11-27 10:00:00', '250.00');
        $repository->save($updated);

        $found = $repository->ofUser(UserId::fromString(self::ALICE));
        self::assertCount(1, $found);
        self::assertConversionEquals($updated, $found[0]);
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

    private function conversion(ConversionId $id, string $userId, string $at, string $amount = '100.00'): Conversion
    {
        $eur = Currency::of('EUR');
        $rate = ExchangeRate::of($eur, Currency::of('USD'), '1.0842', new \DateTimeImmutable('2026-11-27'));

        return Conversion::perform($id, UserId::fromString($userId), Money::of($amount, $eur), $rate, new \DateTimeImmutable($at));
    }

    private static function assertConversionEquals(Conversion $expected, Conversion $actual): void
    {
        self::assertTrue($expected->id()->equals($actual->id()));
        self::assertTrue($expected->userId()->equals($actual->userId()));
        self::assertTrue($expected->source()->equals($actual->source()));
        self::assertTrue($expected->result()->equals($actual->result()));
        self::assertTrue($expected->rate()->base()->equals($actual->rate()->base()));
        self::assertTrue($expected->rate()->quote()->equals($actual->rate()->quote()));
        self::assertSame($expected->rate()->rate(), $actual->rate()->rate());
        self::assertEquals($expected->rate()->date(), $actual->rate()->date());
        self::assertEquals($expected->occurredAt(), $actual->occurredAt());
    }
}
