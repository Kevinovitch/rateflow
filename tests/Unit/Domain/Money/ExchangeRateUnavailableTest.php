<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use PHPUnit\Framework\TestCase;

final class ExchangeRateUnavailableTest extends TestCase
{
    public function testNamesThePairAndKeepsTheCause(): void
    {
        $cause = new \RuntimeException('cause');

        $exception = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('JPY'), $cause);

        self::assertSame('No exchange rate is available from EUR to JPY.', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }
}
