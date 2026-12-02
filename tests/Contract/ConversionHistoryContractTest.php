<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur de ConversionHistory (en mémoire, Doctrine...).
 *
 * Le port n'a pas de lecture (RFL-16) : chaque adaptateur fournit sa fabrique, createHistory(),
 * qui renvoie un historique vide, et relit lui-même une conversion enregistrée, recorded().
 */
abstract class ConversionHistoryContractTest extends TestCase
{
    private const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';
    private const string BOB = '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37';

    abstract protected function createHistory(): ConversionHistory;

    /**
     * La conversion enregistrée sous cet identifiant, relue depuis le stockage de l'adaptateur.
     *
     * @return Conversion|null null si aucune conversion n'a cet identifiant
     */
    abstract protected function recorded(ConversionId $id): ?Conversion;

    public function testRecordedConversionIsKeptAsPerformed(): void
    {
        $history = $this->createHistory();
        $conversion = self::conversion($history->nextIdentity(), self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085');

        $history->record($conversion);

        self::assertRecorded($conversion, $this->recorded($conversion->id()));
    }

    public function testKeepsRateWithTwelveDecimalsExactly(): void
    {
        $history = $this->createHistory();
        $conversion = self::conversion($history->nextIdentity(), self::ALICE, '1000000', 'IDR', '49.94', 'EUR', '0.000049935123');

        $history->record($conversion);

        $found = $this->recorded($conversion->id());
        self::assertRecorded($conversion, $found);
        self::assertSame('0.000049935123', $found?->rate());
    }

    public function testKeepsAmountInCurrencyWithoutDecimals(): void
    {
        $history = $this->createHistory();
        $conversion = self::conversion($history->nextIdentity(), self::ALICE, '100', 'EUR', '16234', 'JPY', '162.34');

        $history->record($conversion);

        $found = $this->recorded($conversion->id());
        self::assertRecorded($conversion, $found);
        self::assertSame('16234', $found?->converted()->amount());
    }

    public function testKeepsConversionBetweenSameCurrencyAtRateOne(): void
    {
        $history = $this->createHistory();
        $conversion = self::conversion($history->nextIdentity(), self::ALICE, '100', 'EUR', '100', 'EUR', '1');

        $history->record($conversion);

        $found = $this->recorded($conversion->id());
        self::assertRecorded($conversion, $found);
        self::assertSame('1', $found?->rate());
    }

    public function testKeepsEveryRecordedConversion(): void
    {
        $history = $this->createHistory();
        $first = self::conversion($history->nextIdentity(), self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085');
        // Même utilisateur, mêmes valeurs : une deuxième conversion, pas un remplacement
        $second = self::conversion($history->nextIdentity(), self::ALICE, '100', 'EUR', '108.50', 'USD', '1.085');
        $other = self::conversion($history->nextIdentity(), self::BOB, '50', 'USD', '46.08', 'EUR', '0.921658986175');

        $history->record($first);
        $history->record($second);
        $history->record($other);

        self::assertRecorded($first, $this->recorded($first->id()));
        self::assertRecorded($second, $this->recorded($second->id()));
        self::assertRecorded($other, $this->recorded($other->id()));
    }

    public function testNothingIsRecordedUnderAnUnusedIdentity(): void
    {
        $history = $this->createHistory();

        self::assertNull($this->recorded($history->nextIdentity()));
    }

    public function testNextIdentityIsUnique(): void
    {
        $history = $this->createHistory();

        $ids = [];
        for ($i = 0; $i < 100; ++$i) {
            $ids[] = $history->nextIdentity()->toString();
        }

        self::assertCount(100, array_unique($ids));
    }

    private static function conversion(
        ConversionId $id,
        string $userId,
        string $sourceAmount,
        string $sourceCurrency,
        string $convertedAmount,
        string $convertedCurrency,
        string $rate,
    ): Conversion {
        return Conversion::performed(
            $id,
            UserId::fromString($userId),
            Money::of($sourceAmount, Currency::of($sourceCurrency)),
            Money::of($convertedAmount, Currency::of($convertedCurrency)),
            $rate,
            new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-02 09:15:42', new \DateTimeZone('UTC')),
        );
    }

    /**
     * Mêmes valeurs, comparées en chaînes : montants à la précision de leur devise, taux sans zéro
     * non significatif, date du taux au jour près, instant à la seconde près.
     */
    private static function assertRecorded(Conversion $expected, ?Conversion $actual): void
    {
        self::assertNotNull($actual);
        self::assertTrue($expected->id()->equals($actual->id()));
        self::assertTrue($expected->userId()->equals($actual->userId()));
        self::assertSame($expected->source()->amount(), $actual->source()->amount());
        self::assertSame($expected->source()->currency()->code(), $actual->source()->currency()->code());
        self::assertSame($expected->converted()->amount(), $actual->converted()->amount());
        self::assertSame($expected->converted()->currency()->code(), $actual->converted()->currency()->code());
        self::assertSame($expected->rate(), $actual->rate());
        self::assertSame($expected->rateDate()->format('Y-m-d'), $actual->rateDate()->format('Y-m-d'));
        self::assertSame($expected->performedAt()->getTimestamp(), $actual->performedAt()->getTimestamp());
    }
}
