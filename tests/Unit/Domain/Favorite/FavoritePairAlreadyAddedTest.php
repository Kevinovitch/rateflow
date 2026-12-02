<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Favorite;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Money\Currency;
use PHPUnit\Framework\TestCase;

final class FavoritePairAlreadyAddedTest extends TestCase
{
    public function testNamesThePairAndKeepsTheCause(): void
    {
        $cause = new \RuntimeException('unique violation');

        $exception = FavoritePairAlreadyAdded::forPair(Currency::of('EUR'), Currency::of('USD'), $cause);

        self::assertSame('The pair EUR → USD is already in your favorites.', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }
}
