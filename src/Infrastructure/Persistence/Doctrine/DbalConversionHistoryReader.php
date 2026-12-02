<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Application\History\ConversionHistoryFilter;
use App\Application\History\ConversionHistoryReader;
use App\Application\History\ConversionHistorySlice;
use App\Application\History\ConversionView;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Lecture de l'historique des conversions dans PostgreSQL, en SQL paramétré via Doctrine DBAL, sans
 * l'ORM : aucune entité reconstituée (docs/adr/0016-lecture-de-l-historique-des-conversions.md).
 *
 * Le filtre commence toujours par user_id et le tri par performed_at DESC : l'index
 * (user_id, performed_at DESC) de la table conversions (ADR 0015) sert la sélection et le tri ;
 * id DESC départage les conversions de la même seconde.
 *
 * Aucun float : PostgreSQL rend montants et taux en texte. Les montants, stockés à 4 décimales
 * (NUMERIC(19, 4)), sont ramenés à la précision de leur devise par Money, sans arrondi (Money refuse
 * toute décimale significative perdue) ; le taux est débarrassé de ses zéros non significatifs par
 * trim_scale(). L'instant est rendu en UTC.
 *
 * Deux requêtes, la page puis le total, hors transaction : une conversion enregistrée entre les deux
 * peut décaler le total d'une unité, ce qui reste sans conséquence pour une liste paginée.
 */
final readonly class DbalConversionHistoryReader implements ConversionHistoryReader
{
    /** Instant à la seconde, avec son décalage, compris par PostgreSQL comme timestamptz */
    private const string TIMESTAMP_FORMAT = 'Y-m-d H:i:sP';

    public function __construct(
        private Connection $connection,
    ) {}

    public function read(ConversionHistoryFilter $filter, int $offset, int $limit): ConversionHistorySlice
    {
        [$where, $parameters] = self::where($filter);

        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT id::text AS id,
                       source_amount::text AS source_amount,
                       source_currency,
                       converted_amount::text AS converted_amount,
                       converted_currency,
                       trim_scale(rate)::text AS rate,
                       rate_date::text AS rate_date,
                       to_char(performed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"+00:00"') AS performed_at
                  FROM conversions
                 WHERE {$where}
                 ORDER BY performed_at DESC, id DESC
                 LIMIT :limit OFFSET :offset
                SQL,
            $parameters + ['limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $total = $this->connection->fetchOne("SELECT count(*) FROM conversions WHERE {$where}", $parameters);
        \assert(\is_int($total) && $total >= 0);

        return new ConversionHistorySlice(array_map(self::view(...), $rows), $total);
    }

    /**
     * Conditions fixes, valeurs toujours passées en paramètres.
     *
     * @return array{string, array<string, string>}
     */
    private static function where(ConversionHistoryFilter $filter): array
    {
        $conditions = ['user_id = :user_id'];
        $parameters = ['user_id' => $filter->userId->toString()];

        if (null !== $filter->source) {
            $conditions[] = 'source_currency = :source';
            $parameters['source'] = $filter->source;
        }

        if (null !== $filter->target) {
            $conditions[] = 'converted_currency = :target';
            $parameters['target'] = $filter->target;
        }

        if (null !== $filter->performedFrom) {
            $conditions[] = 'performed_at >= :performed_from';
            $parameters['performed_from'] = self::timestamp($filter->performedFrom);
        }

        if (null !== $filter->performedBefore) {
            $conditions[] = 'performed_at < :performed_before';
            $parameters['performed_before'] = self::timestamp($filter->performedBefore);
        }

        return [implode(' AND ', $conditions), $parameters];
    }

    private static function timestamp(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format(self::TIMESTAMP_FORMAT);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function view(array $row): ConversionView
    {
        return new ConversionView(
            self::string($row, 'id'),
            self::amount(self::string($row, 'source_amount'), self::string($row, 'source_currency')),
            self::string($row, 'source_currency'),
            self::amount(self::string($row, 'converted_amount'), self::string($row, 'converted_currency')),
            self::string($row, 'converted_currency'),
            self::string($row, 'rate'),
            self::string($row, 'rate_date'),
            self::string($row, 'performed_at'),
        );
    }

    private static function amount(string $amount, string $currency): string
    {
        return Money::of($amount, Currency::of($currency))->amount();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        \assert(\is_string($value));

        return $value;
    }
}
