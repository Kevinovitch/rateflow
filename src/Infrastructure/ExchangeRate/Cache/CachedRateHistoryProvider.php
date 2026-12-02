<?php

declare(strict_types=1);

namespace App\Infrastructure\ExchangeRate\Cache;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\RateHistoryProvider;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterRateHistoryProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Cache en lecture des séries de taux (RFL-31, docs/adr/0023-evolution-d-une-paire.md).
 *
 * Une entrée par paire et par période (premier et dernier jour), valable SERIES_TTL_SECONDS : tant
 * qu'elle existe, le fournisseur décoré n'est pas appelé. Sans repli : si le fournisseur échoue et
 * que l'entrée a expiré, son exception est relancée telle quelle (503 ou 422). Rien n'est écrit en
 * cas d'échec.
 *
 * Même pool que les taux du jour (cache.exchange_rates), clés « history.* » distinctes de celles de
 * CachedExchangeRateProvider (« fresh.* », « last_known.* »), qui ne change pas. Seules des chaînes
 * sont stockées (devises, dates Y-m-d, taux exacts), jamais d'objet sérialisé ni de float. Une
 * entrée illisible est traitée comme absente ; une panne du cache, comme un cache vide.
 */
#[AsDecorator(FrankfurterRateHistoryProvider::class)]
final readonly class CachedRateHistoryProvider implements RateHistoryProvider
{
    /** Durée de vie d'une série : une heure, un nouveau taux publié y apparaît au plus une heure après. */
    public const int SERIES_TTL_SECONDS = 3600;

    private const string DAY_FORMAT = 'Y-m-d';

    public function __construct(
        #[AutowireDecorated]
        private RateHistoryProvider $inner,
        #[Autowire(service: 'cache.exchange_rates')]
        private CacheItemPoolInterface $cache,
    ) {}

    public function ratesBetween(Currency $base, Currency $quote, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): array
    {
        // Aucun taux n'existe entre deux devises identiques : rien à mettre en cache
        if ($base->equals($quote)) {
            return $this->inner->ratesBetween($base, $quote, $firstDay, $lastDay);
        }

        $item = $this->cache->getItem(self::key($base, $quote, $firstDay, $lastDay));

        if ($item->isHit()) {
            $cached = self::read($item->get(), $base, $quote);
            if (null !== $cached) {
                return $cached;
            }
        }

        $rates = $this->inner->ratesBetween($base, $quote, $firstDay, $lastDay);

        // Un échec d'écriture (cache indisponible) est journalisé par le pool et sans effet ici
        $this->cache->save($item->set([
            'base' => $base->code(),
            'quote' => $quote->code(),
            'rates' => array_map(static fn(ExchangeRate $rate): array => [
                'date' => $rate->date()->format(self::DAY_FORMAT),
                'rate' => $rate->rate(),
            ], $rates),
        ])->expiresAfter(self::SERIES_TTL_SECONDS));

        return $rates;
    }

    /**
     * Série stockée pour cette paire, ou null si l'entrée est illisible.
     *
     * @return non-empty-list<ExchangeRate>|null
     */
    private static function read(mixed $value, Currency $base, Currency $quote): ?array
    {
        if (!\is_array($value)
            || ($value['base'] ?? null) !== $base->code()
            || ($value['quote'] ?? null) !== $quote->code()
            || !\is_array($value['rates'] ?? null)
            || [] === $value['rates']
        ) {
            return null;
        }

        $rates = [];
        foreach ($value['rates'] as $entry) {
            $date = \is_array($entry) && \is_string($entry['date'] ?? null) ? self::day($entry['date']) : null;
            if (null === $date || !\is_string($entry['rate'] ?? null)) {
                return null;
            }

            try {
                $rates[] = ExchangeRate::of($base, $quote, $entry['rate'], $date);
            } catch (DomainException) {
                return null;
            }
        }

        return $rates;
    }

    /**
     * Date de publication, à minuit UTC comme celles de l'adaptateur Frankfurter.
     */
    private static function day(string $value): ?\DateTimeImmutable
    {
        $day = \DateTimeImmutable::createFromFormat('!' . self::DAY_FORMAT, $value, new \DateTimeZone('UTC'));

        return false !== $day && $day->format(self::DAY_FORMAT) === $value ? $day : null;
    }

    /**
     * Par exemple « history.EUR.USD.2026-11-02.2026-12-02 » : uniquement des caractères autorisés par PSR-6.
     */
    private static function key(Currency $base, Currency $quote, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): string
    {
        return sprintf('history.%s.%s.%s.%s', $base->code(), $quote->code(), $firstDay->format(self::DAY_FORMAT), $lastDay->format(self::DAY_FORMAT));
    }
}
