<?php

declare(strict_types=1);

namespace App\Application\Conversion;

use App\Application\Bus\CommandHandler;
use App\Application\Bus\EventBus;
use App\Application\Clock\Clock;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\InvalidAmount;
use App\Domain\Money\Exception\InvalidCurrency;
use App\Domain\Money\ExchangeRateProvider;
use App\Domain\Money\Money;
use App\Domain\Money\NamedCurrency;

/**
 * Convertit un montant (RFL-14), puis publie ConversionPerformed.
 *
 * Validation, chaque refus ciblant son champ avec un message et un motif (InvalidConversionInput) :
 * - source et target : codes ISO 4217 en circulation, proposés par le catalogue des devises ;
 * - amount : chaîne décimale, au plus autant de décimales que la devise source, strictement positive
 *   et au plus MAX_AMOUNT (docs/adr/0014-bus-de-commandes-et-d-evenements.md). Vérifié seulement
 *   si la devise source est valide, puisque sa précision en dépend.
 *
 * Deux devises identiques : taux 1, daté de l'instant de la conversion, sans appel au fournisseur
 * de taux. Sinon, le taux du fournisseur (cache et repli compris, ADR 0011) ; seul le montant
 * converti est arrondi, au demi pair, à la précision de la devise cible (ADR 0010).
 *
 * Rien n'est enregistré : le résultat est rendu à l'appelant (écart assumé au CQRS strict, ADR 0014).
 */
final readonly class ConvertCurrencyHandler implements CommandHandler
{
    /** Plafond du montant, dans la devise source, inclus (ADR 0014). */
    public const string MAX_AMOUNT = '1000000000';

    /** Pas de « + », ni exposant, ni séparateur de milliers ; le signe « - » est accepté ici pour être refusé ensuite comme non positif. */
    private const string DECIMAL_PATTERN = '/^-?\d+(\.\d+)?$/D';

    private const string IDENTITY_RATE = '1';
    private const string DATE_FORMAT = 'Y-m-d';

    public function __construct(
        private UserIdResolver $userIds,
        private CurrencyCatalog $catalog,
        private ExchangeRateProvider $rates,
        private EventBus $events,
        private Clock $clock,
    ) {}

    /**
     * @throws UnknownUser                si l'utilisateur n'existe plus
     * @throws InvalidConversionInput     si un champ est refusé
     * @throws CurrencyCatalogUnavailable si la liste des devises ne peut pas être obtenue
     * @throws ExchangeRateUnavailable    si aucun taux n'est disponible (UnsupportedCurrency si la paire n'est pas cotée)
     */
    public function __invoke(ConvertCurrencyCommand $command): ConversionResult
    {
        $userId = $this->userIds->ofEmail($command->userEmail);
        [$amount, $target] = $this->validated($command);
        $source = $amount->currency();

        if ($source->equals($target)) {
            $converted = $amount;
            $rate = self::IDENTITY_RATE;
            $rateDate = $this->clock->now();
        } else {
            $exchangeRate = $this->rates->rateFor($source, $target);
            $converted = $exchangeRate->convert($amount);
            $rate = $exchangeRate->rate();
            $rateDate = $exchangeRate->date();
        }

        $this->events->publish(new ConversionPerformed($userId, $amount, $converted, $rate, $rateDate, $this->clock->now()));

        return new ConversionResult(
            $converted->amount(),
            $target->code(),
            $rate,
            $rateDate->format(self::DATE_FORMAT),
            $source->code(),
            $target->code(),
        );
    }

    /**
     * @return array{Money, Currency} le montant dans la devise source et la devise cible
     *
     * @throws InvalidConversionInput
     * @throws CurrencyCatalogUnavailable
     */
    private function validated(ConvertCurrencyCommand $command): array
    {
        $errors = [];
        $offered = null;

        $source = $this->currency($command->source, ConvertCurrencyCommand::SOURCE, $offered, $errors);
        $target = $this->currency($command->target, ConvertCurrencyCommand::TARGET, $offered, $errors);
        $amount = null !== $source ? $this->amount($command->amount, $source, $errors) : null;

        if ([] !== $errors) {
            throw InvalidConversionInput::withErrors($errors);
        }

        // Sans erreur, chaque valeur a été validée : un refus a toujours son message
        \assert(null !== $amount && null !== $target);

        return [$amount, $target];
    }

    /**
     * @param list<string>|null                                    $offered codes du catalogue, lus au premier besoin
     * @param array<string, array{ConversionInputRefusal, string}> $errors  champ => [motif, message]
     *
     * @throws CurrencyCatalogUnavailable
     */
    private function currency(string $code, string $field, ?array &$offered, array &$errors): ?Currency
    {
        try {
            $currency = Currency::of($code);
        } catch (InvalidCurrency) {
            $errors[$field] = [ConversionInputRefusal::UnknownCurrency, sprintf('"%s" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").', $code)];

            return null;
        }

        $offered ??= array_map(
            static fn(NamedCurrency $named): string => $named->currency()->code(),
            $this->catalog->currencies(),
        );

        if (!\in_array($currency->code(), $offered, true)) {
            $errors[$field] = [ConversionInputRefusal::UnavailableCurrency, sprintf('The currency "%s" is not available for conversion.', $code)];

            return null;
        }

        return $currency;
    }

    /**
     * @param array<string, array{ConversionInputRefusal, string}> $errors champ => [motif, message]
     */
    private function amount(string $value, Currency $currency, array &$errors): ?Money
    {
        $field = ConvertCurrencyCommand::AMOUNT;

        if (1 !== preg_match(self::DECIMAL_PATTERN, $value)) {
            $errors[$field] = [ConversionInputRefusal::AmountNotDecimal, 'This value should be a decimal number written as a string, e.g. "100.50".'];

            return null;
        }

        try {
            $amount = Money::of($value, $currency);
        } catch (InvalidAmount $exception) {
            // Le format est vérifié ci-dessus : seule reste la précision, propre à la devise
            $errors[$field] = [ConversionInputRefusal::AmountTooPrecise, $exception->getMessage()];

            return null;
        }

        if (!$amount->isPositive()) {
            $errors[$field] = [ConversionInputRefusal::AmountNotPositive, 'This value should be strictly positive.'];

            return null;
        }

        if ($amount->isGreaterThan(Money::of(self::MAX_AMOUNT, $currency))) {
            $errors[$field] = [ConversionInputRefusal::AmountTooLarge, sprintf('This value should be less than or equal to %s.', self::MAX_AMOUNT)];

            return null;
        }

        return $amount;
    }
}
