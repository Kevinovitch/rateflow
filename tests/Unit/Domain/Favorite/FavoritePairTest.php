<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Favorite;

use App\Domain\Favorite\Exception\SameCurrencyPair;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Favorite\FavoritePairId;
use App\Domain\Money\Currency;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

final class FavoritePairTest extends TestCase
{
    private const string PAIR_ID = '0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e9f';
    private const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';
    private const string BOB = '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37';

    public function testKeepsItsUserAndCurrencies(): void
    {
        $pair = self::pair(self::ALICE, 'EUR', 'USD');

        self::assertTrue($pair->id()->equals(FavoritePairId::fromString(self::PAIR_ID)));
        self::assertTrue($pair->userId()->equals(UserId::fromString(self::ALICE)));
        self::assertSame('EUR', $pair->source()->code());
        self::assertSame('USD', $pair->target()->code());
    }

    public function testRejectsTheSameCurrencyAsSourceAndTarget(): void
    {
        $this->expectException(SameCurrencyPair::class);
        $this->expectExceptionMessage('The source and target currencies must differ, both are "EUR".');

        self::pair(self::ALICE, 'EUR', 'EUR');
    }

    public function testIsTheSamePairForTheSameUserSourceAndTargetWhateverTheId(): void
    {
        $pair = self::pair(self::ALICE, 'EUR', 'USD');
        $other = FavoritePair::add(FavoritePairId::fromString('5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37'), UserId::fromString(self::ALICE), Currency::of('EUR'), Currency::of('USD'));

        self::assertTrue($pair->isSamePairAs($other));
    }

    public function testDirectionAndUserMatter(): void
    {
        $pair = self::pair(self::ALICE, 'EUR', 'USD');

        self::assertFalse($pair->isSamePairAs(self::pair(self::ALICE, 'USD', 'EUR')));
        self::assertFalse($pair->isSamePairAs(self::pair(self::ALICE, 'EUR', 'GBP')));
        self::assertFalse($pair->isSamePairAs(self::pair(self::ALICE, 'GBP', 'USD')));
        self::assertFalse($pair->isSamePairAs(self::pair(self::BOB, 'EUR', 'USD')));
    }

    private static function pair(string $userId, string $source, string $target): FavoritePair
    {
        return FavoritePair::add(FavoritePairId::fromString(self::PAIR_ID), UserId::fromString($userId), Currency::of($source), Currency::of($target));
    }
}
