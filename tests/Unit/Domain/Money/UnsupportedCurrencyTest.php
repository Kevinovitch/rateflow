<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\UnsupportedCurrency;
use PHPUnit\Framework\TestCase;

final class UnsupportedCurrencyTest extends TestCase
{
    public function testNamesThePairAndKeepsTheCause(): void
    {
        $cause = new \RuntimeException('cause');

        $exception = UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('KWD'), $cause);

        self::assertSame('No exchange rate is available from EUR to KWD. The rate source does not support this currency pair.', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }
}
