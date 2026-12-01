<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Cache;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;
use App\Domain\Money\CurrencyCatalog;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterCurrencyCatalog;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Cache en lecture de la liste des devises, avec repli sur la dernière liste connue (RFL-13),
 * sur le modèle de CachedExchangeRateProvider (docs/adr/0011-cache-des-taux-et-repli.md).
 *
 * Deux entrées, dans le pool des données de Frankfurter (cache.exchange_rates, Redis) :
 * - « fraîche » : conservée 24 h ; tant qu'elle existe, le catalogue décoré n'est pas appelé.
 *   Durée fixe, contrairement aux taux : la liste des devises ne change pas à chaque publication ;
 * - « dernière connue » : réécrite à chaque succès, conservée 7 jours, lue uniquement en repli
 *   quand le catalogue décoré lève CurrencyCatalogUnavailable.
 *
 * Seules des chaînes sont stockées (code et nom de chaque devise), jamais d'objet sérialisé.
 * Une entrée illisible est traitée comme absente ; une panne du cache, comme un cache vide.
 */
#[AsDecorator(FrankfurterCurrencyCatalog::class)]
final readonly class CachedCurrencyCatalog implements CurrencyCatalog
{
    public const int FRESH_TTL_SECONDS = 24 * 3600;
    public const int LAST_KNOWN_TTL_SECONDS = 7 * 24 * 3600;

    /** Clés PSR-6, distinctes de celles des taux (« fresh.EUR.USD ») du même pool. */
    private const string FRESH_KEY = 'currencies.fresh';
    private const string LAST_KNOWN_KEY = 'currencies.last_known';

    public function __construct(
        #[AutowireDecorated]
        private CurrencyCatalog $inner,
        #[Autowire(service: 'cache.exchange_rates')]
        private CacheItemPoolInterface $cache,
    ) {}

    public function currencies(): array
    {
        $items = $this->items();

        $fresh = self::read($items[self::FRESH_KEY]);
        if (null !== $fresh) {
            return $fresh;
        }

        try {
            $currencies = $this->inner->currencies();
        } catch (CurrencyCatalogUnavailable $exception) {
            return self::read($items[self::LAST_KNOWN_KEY]) ?? throw $exception;
        }

        $this->write($items, $currencies);

        return $currencies;
    }

    /**
     * Les deux entrées, lues en un seul aller-retour.
     *
     * @return array{'currencies.fresh': CacheItemInterface, 'currencies.last_known': CacheItemInterface}
     */
    private function items(): array
    {
        $byKey = [];
        foreach ($this->cache->getItems([self::FRESH_KEY, self::LAST_KNOWN_KEY]) as $item) {
            if ($item instanceof CacheItemInterface) {
                $byKey[$item->getKey()] = $item;
            }
        }

        return [
            self::FRESH_KEY => $byKey[self::FRESH_KEY] ?? $this->cache->getItem(self::FRESH_KEY),
            self::LAST_KNOWN_KEY => $byKey[self::LAST_KNOWN_KEY] ?? $this->cache->getItem(self::LAST_KNOWN_KEY),
        ];
    }

    /**
     * @param array{'currencies.fresh': CacheItemInterface, 'currencies.last_known': CacheItemInterface} $items
     * @param list<NamedCurrency>                                                                        $currencies
     */
    private function write(array $items, array $currencies): void
    {
        $value = array_map(
            static fn(NamedCurrency $currency): array => ['code' => $currency->currency()->code(), 'name' => $currency->name()],
            $currencies,
        );

        // Un échec d'écriture (cache indisponible) est journalisé par le pool et sans effet ici
        $this->cache->saveDeferred($items[self::FRESH_KEY]->set($value)->expiresAfter(self::FRESH_TTL_SECONDS));
        $this->cache->saveDeferred($items[self::LAST_KNOWN_KEY]->set($value)->expiresAfter(self::LAST_KNOWN_TTL_SECONDS));
        $this->cache->commit();
    }

    /**
     * Liste stockée, ou null si l'entrée est absente, expirée ou illisible (en tout ou en partie).
     *
     * @return list<NamedCurrency>|null
     */
    private static function read(CacheItemInterface $item): ?array
    {
        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();
        if (!\is_array($value) || [] === $value) {
            return null;
        }

        $currencies = [];
        foreach ($value as $entry) {
            if (!\is_array($entry) || !\is_string($entry['code'] ?? null) || !\is_string($entry['name'] ?? null)) {
                return null;
            }

            try {
                $currencies[] = NamedCurrency::of(Currency::of($entry['code']), $entry['name']);
            } catch (DomainException) {
                return null;
            }
        }

        return $currencies;
    }
}
