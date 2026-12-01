<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use PHPUnit\Framework\TestCase;

final class CurrencyCatalogUnavailableTest extends TestCase
{
    public function testKeepsTheCause(): void
    {
        $cause = new \RuntimeException('cause');

        $exception = CurrencyCatalogUnavailable::because($cause);

        self::assertSame('The list of currencies is not available.', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }
}
