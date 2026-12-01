<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Cache;

use App\Application\Clock\Clock;
use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\ExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterExchangeRateProvider;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Cache en lecture avec repli sur le dernier taux connu (docs/adr/0011-cache-des-taux-et-repli.md).
 *
 * Deux entrées par paire :
 * - « frais » : valable jusqu'à la prochaine publication de la BCE (16:30, Europe/Berlin) ;
 *   tant qu'elle existe, le fournisseur décoré n'est pas appelé ;
 * - « dernier connu » : réécrite à chaque succès, conservée 7 jours, lue uniquement en repli
 *   quand le fournisseur lève ExchangeRateUnavailable. Le taux servi garde sa date d'origine.
 *
 * UnsupportedCurrency (la source ne cote pas la paire) n'est jamais servie en repli : réessayer
 * ou servir un ancien taux n'aurait pas de sens. Rien n'est écrit dans le cache en cas d'échec.
 *
 * Seules des chaînes sont stockées (devises, taux exact, date), jamais d'objet sérialisé ni de float.
 * Une panne du cache n'interrompt rien : les pools Symfony journalisent l'erreur et répondent
 * comme un cache vide.
 */
#[AsDecorator(FrankfurterExchangeRateProvider::class)]
final readonly class CachedExchangeRateProvider implements ExchangeRateProvider
{
    /** Durée de conservation du dernier taux connu, servi en repli. */
    public const int LAST_KNOWN_TTL_SECONDS = 7 * 24 * 3600;

    /** Publication quotidienne des taux de référence de la BCE, heure de Francfort. */
    private const string PUBLICATION_TIMEZONE = 'Europe/Berlin';
    private const int PUBLICATION_HOUR = 16;
    private const int PUBLICATION_MINUTE = 30;

    /** Microsecondes et identifiant de fuseau : la date relue est identique à la date écrite. */
    private const string DATE_FORMAT = 'Y-m-d\TH:i:s.u e';

    private const string FRESH = 'fresh';
    private const string LAST_KNOWN = 'last_known';

    public function __construct(
        #[AutowireDecorated]
        private ExchangeRateProvider $inner,
        #[Autowire(service: 'cache.exchange_rates')]
        private CacheItemPoolInterface $cache,
        private Clock $clock,
    ) {}

    public function rateFor(Currency $base, Currency $quote): ExchangeRate
    {
        // Aucun taux n'existe entre deux devises identiques : rien à mettre en cache
        if ($base->equals($quote)) {
            return $this->inner->rateFor($base, $quote);
        }

        $items = $this->items($base, $quote);

        $fresh = $this->read($items[self::FRESH], $base, $quote);
        if (null !== $fresh) {
            return $fresh;
        }

        try {
            $rate = $this->inner->rateFor($base, $quote);
        } catch (UnsupportedCurrency $exception) {
            throw $exception;
        } catch (ExchangeRateUnavailable $exception) {
            return $this->read($items[self::LAST_KNOWN], $base, $quote) ?? throw $exception;
        }

        $this->write($items, $rate);

        return $rate;
    }

    /**
     * Les deux entrées de la paire, lues en un seul aller-retour.
     *
     * @return array{fresh: CacheItemInterface, last_known: CacheItemInterface}
     */
    private function items(Currency $base, Currency $quote): array
    {
        $freshKey = self::key(self::FRESH, $base, $quote);
        $lastKnownKey = self::key(self::LAST_KNOWN, $base, $quote);

        $byKey = [];
        foreach ($this->cache->getItems([$freshKey, $lastKnownKey]) as $item) {
            if ($item instanceof CacheItemInterface) {
                $byKey[$item->getKey()] = $item;
            }
        }

        return [
            self::FRESH => $byKey[$freshKey] ?? $this->cache->getItem($freshKey),
            self::LAST_KNOWN => $byKey[$lastKnownKey] ?? $this->cache->getItem($lastKnownKey),
        ];
    }

    /**
     * @param array{fresh: CacheItemInterface, last_known: CacheItemInterface} $items
     */
    private function write(array $items, ExchangeRate $rate): void
    {
        $value = [
            'base' => $rate->base()->code(),
            'quote' => $rate->quote()->code(),
            'rate' => $rate->rate(),
            'date' => $rate->date()->format(self::DATE_FORMAT),
        ];

        // Un échec d'écriture (cache indisponible) est journalisé par le pool et sans effet ici
        $this->cache->saveDeferred($items[self::FRESH]->set($value)->expiresAfter($this->secondsUntilNextPublication()));
        $this->cache->saveDeferred($items[self::LAST_KNOWN]->set($value)->expiresAfter(self::LAST_KNOWN_TTL_SECONDS));
        $this->cache->commit();
    }

    /**
     * Taux stocké pour cette paire, ou null si l'entrée est absente, expirée ou illisible.
     */
    private function read(CacheItemInterface $item, Currency $base, Currency $quote): ?ExchangeRate
    {
        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();
        if (!\is_array($value)
            || ($value['base'] ?? null) !== $base->code()
            || ($value['quote'] ?? null) !== $quote->code()
            || !\is_string($value['rate'] ?? null)
            || !\is_string($value['date'] ?? null)
        ) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $value['date']);
        if (false === $date || $date->format(self::DATE_FORMAT) !== $value['date']) {
            return null;
        }

        try {
            return ExchangeRate::of($base, $quote, $value['rate'], $date);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * Prochaine publication de la BCE : aujourd'hui à 16:30 (Europe/Berlin) si cette heure
     * n'est pas encore atteinte, sinon demain à 16:30.
     *
     * Durée relative plutôt que date absolue : le cache compare l'expiration à sa propre horloge.
     *
     * @return positive-int
     */
    private function secondsUntilNextPublication(): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone(self::PUBLICATION_TIMEZONE));
        $publication = $now->setTime(self::PUBLICATION_HOUR, self::PUBLICATION_MINUTE);

        if ($now >= $publication) {
            $publication = $publication->modify('+1 day')->setTime(self::PUBLICATION_HOUR, self::PUBLICATION_MINUTE);
        }

        return max(1, $publication->getTimestamp() - $now->getTimestamp());
    }

    /**
     * Par exemple « fresh.EUR.USD » : uniquement des caractères autorisés par PSR-6.
     */
    private static function key(string $entry, Currency $base, Currency $quote): string
    {
        return $entry . '.' . $base->code() . '.' . $quote->code();
    }
}
