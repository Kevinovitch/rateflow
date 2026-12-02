<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Money;

use App\Domain\Money\Exception\InvalidPeriod;
use App\Domain\Money\Period;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PeriodTest extends TestCase
{
    public function testTheListIsClosed(): void
    {
        self::assertSame(['1W', '1M', '3M', '1Y'], Period::values());
    }

    /**
     * @return iterable<string, array{string, Period}>
     */
    public static function supportedValues(): iterable
    {
        yield 'une semaine' => ['1W', Period::OneWeek];
        yield 'un mois' => ['1M', Period::OneMonth];
        yield 'trois mois' => ['3M', Period::ThreeMonths];
        yield 'un an' => ['1Y', Period::OneYear];
    }

    #[DataProvider('supportedValues')]
    public function testAcceptsASupportedValue(string $value, Period $expected): void
    {
        self::assertSame($expected, Period::of($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedValues(): iterable
    {
        yield 'cinq ans' => ['5Y'];
        yield 'six mois' => ['6M'];
        yield 'un jour' => ['1D'];
        yield 'minuscules' => ['1m'];
        yield 'blancs autour' => [' 1M '];
        yield 'vide' => [''];
        yield 'nom du cas' => ['OneMonth'];
    }

    #[DataProvider('refusedValues')]
    public function testRefusesAnyOtherValue(string $value): void
    {
        try {
            Period::of($value);
            self::fail(sprintf('"%s" should be refused.', $value));
        } catch (InvalidPeriod $exception) {
            self::assertSame(sprintf('"%s" is not a supported period (expected one of 1W, 1M, 3M, 1Y).', $value), $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{Period, string, string}>
     */
    public static function firstDays(): iterable
    {
        yield '1W' => [Period::OneWeek, '2026-12-02', '2026-11-25'];
        yield '1M' => [Period::OneMonth, '2026-12-02', '2026-11-02'];
        yield '3M' => [Period::ThreeMonths, '2026-12-02', '2026-09-02'];
        yield '1Y' => [Period::OneYear, '2026-12-02', '2025-12-02'];
        yield '1W à cheval sur deux années' => [Period::OneWeek, '2027-01-03', '2026-12-27'];
        yield '1M depuis un 31, mois précédent plus court' => [Period::OneMonth, '2026-03-31', '2026-02-28'];
        yield '1M depuis un 31, février bissextile' => [Period::OneMonth, '2028-03-31', '2028-02-29'];
        yield '3M depuis un 31, mois de 30 jours' => [Period::ThreeMonths, '2026-12-31', '2026-09-30'];
        yield '1Y depuis un 29 février' => [Period::OneYear, '2028-02-29', '2027-02-28'];
        yield '1M en janvier, année précédente' => [Period::OneMonth, '2027-01-15', '2026-12-15'];
    }

    #[DataProvider('firstDays')]
    public function testFirstDayOfThePeriodEndingOnAGivenDay(Period $period, string $lastDay, string $expected): void
    {
        $firstDay = $period->firstDay(new \DateTimeImmutable($lastDay . ' 17:45', new \DateTimeZone('Europe/Berlin')));

        self::assertSame($expected . ' 00:00:00 Europe/Berlin', $firstDay->format('Y-m-d H:i:s e'));
    }
}
