<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Conversion;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionId;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

final class ConversionTest extends TestCase
{
    public function testPerformComputesResultWithTheRate(): void
    {
        $id = ConversionId::fromString('5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37');
        $userId = UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91');
        $source = Money::of('100.00', Currency::of('EUR'));
        $rate = $this->eurToUsd();
        $at = new \DateTimeImmutable('2026-11-28 14:30:00');

        $conversion = Conversion::perform($id, $userId, $source, $rate, $at);

        self::assertSame($id, $conversion->id());
        self::assertSame($userId, $conversion->userId());
        self::assertSame($source, $conversion->source());
        self::assertSame($rate, $conversion->rate());
        self::assertSame($at, $conversion->occurredAt());
        self::assertSame('108.42', $conversion->result()->amount());
        self::assertSame('USD', $conversion->result()->currency()->code());
    }

    public function testRejectsSourceNotInBaseCurrency(): void
    {
        $this->expectException(CurrencyMismatch::class);

        Conversion::perform(
            ConversionId::fromString('5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37'),
            UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'),
            Money::of('100.00', Currency::of('GBP')),
            $this->eurToUsd(),
            new \DateTimeImmutable('2026-11-28 14:30:00'),
        );
    }

    private function eurToUsd(): ExchangeRate
    {
        return ExchangeRate::of(Currency::of('EUR'), Currency::of('USD'), '1.0842', new \DateTimeImmutable('2026-11-27'));
    }
}
