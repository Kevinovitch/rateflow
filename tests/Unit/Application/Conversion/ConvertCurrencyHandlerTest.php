<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Conversion;

use App\Application\Conversion\ConversionInputRefusal;
use App\Application\Conversion\ConversionPerformed;
use App\Application\Conversion\ConversionResult;
use App\Application\Conversion\ConvertCurrencyCommand;
use App\Application\Conversion\ConvertCurrencyHandler;
use App\Application\Conversion\InvalidConversionInput;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use App\Domain\Money\NamedCurrency;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\InMemoryCurrencyCatalog;
use App\Tests\Double\InMemoryUserRepository;
use App\Tests\Double\RecordingEventBus;
use App\Tests\Double\SpyCurrencyCatalog;
use App\Tests\Double\SpyExchangeRateProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConvertCurrencyHandlerTest extends TestCase
{
    private const string EMAIL = 'alice@example.com';

    private InMemoryUserRepository $users;
    private SpyExchangeRateProvider $rates;
    private RecordingEventBus $events;
    private FrozenClock $clock;
    private User $user;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->user = User::register(
            $this->users->nextIdentity(),
            Email::fromString(self::EMAIL),
            HashedPassword::fromString('secret-hash'),
            new \DateTimeImmutable('2026-11-30 08:00:00', new \DateTimeZone('UTC')),
        );
        $this->users->save($this->user);

        $this->rates = new SpyExchangeRateProvider(
            self::rate('EUR', 'USD', '1.0850'),
            self::rate('EUR', 'JPY', '162.34'),
            self::rate('USD', 'EUR', '0.921658986175'),
        );
        $this->events = new RecordingEventBus();
        $this->clock = new FrozenClock(new \DateTimeImmutable('2026-12-02 09:15:00', new \DateTimeZone('UTC')));
    }

    public function testConvertsWithTheRateOfTheProviderAndPublishesOneEvent(): void
    {
        $result = $this->convert('100', 'EUR', 'USD');

        self::assertEquals(new ConversionResult('108.50', 'USD', '1.085', '2026-12-01', 'EUR', 'USD'), $result);
        self::assertSame(1, $this->rates->calls);

        self::assertCount(1, $this->events->published);
        $event = $this->events->published[0];
        self::assertInstanceOf(ConversionPerformed::class, $event);
        self::assertTrue($event->userId->equals($this->user->id()));
        self::assertTrue($event->source->equals(Money::of('100.00', Currency::of('EUR'))));
        self::assertTrue($event->converted->equals(Money::of('108.50', Currency::of('USD'))));
        self::assertSame('1.085', $event->rate);
        self::assertEquals(new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')), $event->rateDate);
        // Instant de la conversion (Clock), distinct de la date du taux
        self::assertEquals($this->clock->now(), $event->occurredAt);
    }

    public function testSameCurrencyHasRateOneWithoutCallingTheProvider(): void
    {
        $result = $this->convert('100', 'EUR', 'EUR');

        self::assertEquals(new ConversionResult('100.00', 'EUR', '1', '2026-12-02', 'EUR', 'EUR'), $result);
        self::assertSame(0, $this->rates->calls);

        self::assertCount(1, $this->events->published);
        $event = $this->events->published[0];
        self::assertInstanceOf(ConversionPerformed::class, $event);
        self::assertTrue($event->converted->equals(Money::of('100', Currency::of('EUR'))));
        self::assertSame('1', $event->rate);
        self::assertEquals($this->clock->now(), $event->rateDate);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function roundings(): iterable
    {
        // [montant, source, cible, montant converti attendu] ; seul le résultat est arrondi, jamais le taux
        // 0.05 × 1.085 = 0.05425 → 0.05
        yield 'arrondi inférieur' => ['0.05', 'EUR', 'USD', '0.05'];
        // 0.10 × 1.085 = 0.1085 → 0.11
        yield 'arrondi supérieur' => ['0.10', 'EUR', 'USD', '0.11'];
        // 10.00 × 1.085 = 10.85 : exact
        yield 'exact' => ['10', 'EUR', 'USD', '10.85'];
        // 1.01 × 162.34 = 163.9634 → 164, à la précision du yen (0 décimale)
        yield 'précision de la devise cible' => ['1.01', 'EUR', 'JPY', '164'];
        // 0.50 × 0.921658986175 = 0.4608294930875 → 0.46, taux à 12 décimales utilisé tel quel
        yield 'taux à 12 décimales' => ['0.5', 'USD', 'EUR', '0.46'];
        // Demi pair : 0.02 × 0.25 = 0.005 → 0.00 ; 0.06 × 0.25 = 0.015 → 0.02
        yield 'demi pair, vers le bas' => ['0.02', 'EUR', 'GBP', '0.00'];
        yield 'demi pair, vers le haut' => ['0.06', 'EUR', 'GBP', '0.02'];
    }

    #[DataProvider('roundings')]
    public function testRoundsOnlyTheConvertedAmountHalfEvenAtTheTargetPrecision(string $amount, string $source, string $target, string $expected): void
    {
        $this->rates->add(self::rate('EUR', 'GBP', '0.25'));

        self::assertSame($expected, $this->convert($amount, $source, $target)->amount);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, ConversionInputRefusal}>
     */
    public static function invalidInputs(): iterable
    {
        // [montant, source, cible, champ en erreur, message, motif]
        yield 'montant négatif' => ['-5', 'EUR', 'USD', 'amount', 'This value should be strictly positive.', ConversionInputRefusal::AmountNotPositive];
        yield 'montant nul' => ['0.00', 'EUR', 'USD', 'amount', 'This value should be strictly positive.', ConversionInputRefusal::AmountNotPositive];
        yield 'montant non décimal' => ['1e3', 'EUR', 'USD', 'amount', 'This value should be a decimal number written as a string, e.g. "100.50".', ConversionInputRefusal::AmountNotDecimal];
        yield 'montant avec virgule' => ['100,50', 'EUR', 'USD', 'amount', 'This value should be a decimal number written as a string, e.g. "100.50".', ConversionInputRefusal::AmountNotDecimal];
        yield 'montant avec signe +' => ['+100', 'EUR', 'USD', 'amount', 'This value should be a decimal number written as a string, e.g. "100.50".', ConversionInputRefusal::AmountNotDecimal];
        yield 'décimales en trop pour EUR' => ['100.123', 'EUR', 'USD', 'amount', 'Amount "100.123" has more than 2 decimal(s), the precision of EUR.', ConversionInputRefusal::AmountTooPrecise];
        yield 'décimale en trop pour JPY' => ['100.5', 'JPY', 'EUR', 'amount', 'Amount "100.5" has more than 0 decimal(s), the precision of JPY.', ConversionInputRefusal::AmountTooPrecise];
        yield 'au-delà du plafond' => ['1000000000.01', 'EUR', 'USD', 'amount', 'This value should be less than or equal to 1000000000.', ConversionInputRefusal::AmountTooLarge];
        yield 'code inconnu en cible' => ['100', 'EUR', 'XYZ', 'target', '"XYZ" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").', ConversionInputRefusal::UnknownCurrency];
        yield 'code en minuscules' => ['100', 'eur', 'USD', 'source', '"eur" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").', ConversionInputRefusal::UnknownCurrency];
        yield 'devise ISO hors catalogue' => ['100', 'EUR', 'RUB', 'target', 'The currency "RUB" is not available for conversion.', ConversionInputRefusal::UnavailableCurrency];
    }

    #[DataProvider('invalidInputs')]
    public function testRefusesInvalidInputTargetingTheFieldWithoutRateNorEvent(string $amount, string $source, string $target, string $field, string $message, ConversionInputRefusal $refusal): void
    {
        try {
            $this->convert($amount, $source, $target);
            self::fail('InvalidConversionInput expected.');
        } catch (InvalidConversionInput $exception) {
            self::assertSame([$field => $message], $exception->errors());
            self::assertSame([$field => $refusal], $exception->refusals());
            self::assertSame($field . ': ' . $message, $exception->getMessage());
        }

        self::assertSame(0, $this->rates->calls);
        self::assertSame([], $this->events->published);
    }

    public function testMaximumAmountIsAccepted(): void
    {
        self::assertSame('1085000000.00', $this->convert('1000000000', 'EUR', 'USD')->amount);
    }

    public function testReportsEveryInvalidField(): void
    {
        try {
            $this->convert('-5', 'XYZ', 'ABC');
            self::fail('InvalidConversionInput expected.');
        } catch (InvalidConversionInput $exception) {
            // Montant non vérifié : sa précision dépend de la devise source, invalide
            self::assertSame(['source', 'target'], array_keys($exception->errors()));
        }

        try {
            $this->convert('-5', 'EUR', 'XYZ');
            self::fail('InvalidConversionInput expected.');
        } catch (InvalidConversionInput $exception) {
            self::assertSame(['target', 'amount'], array_keys($exception->errors()));
        }
    }

    public function testReadsTheCatalogOnceForBothCurrencies(): void
    {
        $catalog = new SpyCurrencyCatalog(self::named('EUR'), self::named('USD'));

        $this->handler($catalog)(new ConvertCurrencyCommand(self::EMAIL, '100', 'EUR', 'USD'));

        self::assertSame(1, $catalog->calls);
    }

    public function testCatalogUnavailableIsRethrownWithoutEvent(): void
    {
        $failure = CurrencyCatalogUnavailable::because();
        $catalog = new SpyCurrencyCatalog();
        $catalog->failWith($failure);

        try {
            $this->handler($catalog)(new ConvertCurrencyCommand(self::EMAIL, '100', 'EUR', 'USD'));
            self::fail('CurrencyCatalogUnavailable expected.');
        } catch (CurrencyCatalogUnavailable $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame([], $this->events->published);
    }

    public function testRateUnavailableIsRethrownWithoutEvent(): void
    {
        $failure = ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD'));
        $this->rates->failWith($failure);

        try {
            $this->convert('100', 'EUR', 'USD');
            self::fail('ExchangeRateUnavailable expected.');
        } catch (ExchangeRateUnavailable $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame([], $this->events->published);
    }

    public function testUnsupportedPairIsRethrownWithoutEvent(): void
    {
        $failure = UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('USD'));
        $this->rates->failWith($failure);

        $this->expectExceptionObject($failure);

        try {
            $this->convert('100', 'EUR', 'USD');
        } finally {
            self::assertSame([], $this->events->published);
        }
    }

    public function testUnknownOrMalformedUserIsRefusedBeforeAnyWork(): void
    {
        foreach (['bob@example.com', 'not-an-email'] as $email) {
            try {
                $this->handler()(new ConvertCurrencyCommand($email, '100', 'EUR', 'USD'));
                self::fail('UnknownUser expected.');
            } catch (UnknownUser $exception) {
                self::assertSame(sprintf('No user has the email address "%s".', $email), $exception->getMessage());
            }
        }

        self::assertSame(0, $this->rates->calls);
        self::assertSame([], $this->events->published);
    }

    private function convert(string $amount, string $source, string $target): ConversionResult
    {
        return $this->handler()(new ConvertCurrencyCommand(self::EMAIL, $amount, $source, $target));
    }

    private function handler(?CurrencyCatalog $catalog = null): ConvertCurrencyHandler
    {
        return new ConvertCurrencyHandler(
            new UserIdResolver($this->users),
            $catalog ?? new InMemoryCurrencyCatalog(...array_map(self::named(...), ['EUR', 'USD', 'JPY', 'GBP'])),
            $this->rates,
            $this->events,
            $this->clock,
        );
    }

    private static function named(string $code): NamedCurrency
    {
        return NamedCurrency::of(Currency::of($code), $code . ' name');
    }

    private static function rate(string $base, string $quote, string $rate): ExchangeRate
    {
        return ExchangeRate::of(Currency::of($base), Currency::of($quote), $rate, new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')));
    }
}
