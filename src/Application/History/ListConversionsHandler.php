<?php

declare(strict_types=1);

namespace App\Application\History;

use App\Application\Bus\QueryHandler;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;

/**
 * Lit une page de l'historique des conversions de l'utilisateur authentifié (RFL-16,
 * docs/adr/0016-lecture-de-l-historique-des-conversions.md).
 *
 * Validation, chaque refus ciblant son paramètre (InvalidHistoryQuery) :
 * - page : entier, au moins 1 (1 par défaut) ;
 * - itemsPerPage : entier de 1 à MAX_ITEMS_PER_PAGE (DEFAULT_ITEMS_PER_PAGE par défaut) ;
 * - from et to : dates YYYY-MM-DD existantes, from au plus tard le jour de to.
 *
 * source et target sont comparés à l'identique aux devises enregistrées, sans validation : une
 * devise inconnue ou hors du catalogue ne retient simplement aucune conversion.
 *
 * Les jours from et to, tous deux inclus, sont ceux du fuseau configuré (Europe/Paris,
 * paramètre app.conversion_history.timezone), heure d'été comprise : les conversions retenues sont
 * celles effectuées dans [from 00:00 ; lendemain de to 00:00[ de ce fuseau.
 */
final readonly class ListConversionsHandler implements QueryHandler
{
    public const int DEFAULT_PAGE = 1;
    public const int DEFAULT_ITEMS_PER_PAGE = 30;
    public const int MAX_ITEMS_PER_PAGE = 100;

    private const string INTEGER_PATTERN = '/^\d+$/D';
    private const string DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}$/D';
    private const string DATE_FORMAT = 'Y-m-d';

    private \DateTimeZone $timezone;

    /**
     * @param string $timezone fuseau des jours des filtres from et to, par exemple « Europe/Paris »
     *
     * @throws \Exception si le fuseau est inconnu (erreur de configuration)
     */
    public function __construct(
        private ConversionHistoryReader $reader,
        private UserIdResolver $userIds,
        string $timezone,
    ) {
        $this->timezone = new \DateTimeZone($timezone);
    }

    /**
     * @throws UnknownUser         si l'utilisateur n'existe plus
     * @throws InvalidHistoryQuery si un paramètre est refusé
     */
    public function __invoke(ListConversions $query): ConversionHistoryPage
    {
        $userId = $this->userIds->ofEmail($query->userEmail);

        $errors = [];
        // Page la plus haute dont le décalage ((page - 1) × itemsPerPage) reste un entier
        $page = self::integer($query->page, self::DEFAULT_PAGE, intdiv(\PHP_INT_MAX, self::MAX_ITEMS_PER_PAGE), ListConversions::PAGE, 'This value should be a positive integer.', $errors);
        $itemsPerPage = self::integer(
            $query->itemsPerPage,
            self::DEFAULT_ITEMS_PER_PAGE,
            self::MAX_ITEMS_PER_PAGE,
            ListConversions::ITEMS_PER_PAGE,
            sprintf('This value should be an integer between 1 and %d.', self::MAX_ITEMS_PER_PAGE),
            $errors,
        );
        $from = $this->day($query->from, ListConversions::FROM, $errors);
        $to = $this->day($query->to, ListConversions::TO, $errors);

        if (null !== $from && null !== $to && $from > $to) {
            $errors[ListConversions::TO] = sprintf('This value should be on or after "%s" (%s).', ListConversions::FROM, $from->format(self::DATE_FORMAT));
        }

        if ([] !== $errors) {
            throw InvalidHistoryQuery::withErrors($errors);
        }

        // Sans erreur, page et itemsPerPage ont été validés
        \assert(null !== $page && null !== $itemsPerPage);

        $slice = $this->reader->read(
            new ConversionHistoryFilter(
                $userId,
                $query->source,
                $query->target,
                $from,
                $to?->modify('+1 day'),
            ),
            ($page - 1) * $itemsPerPage,
            $itemsPerPage,
        );

        return new ConversionHistoryPage($slice->conversions, $slice->total, $page, $itemsPerPage);
    }

    /**
     * @param int<1, max>           $default
     * @param int<1, max>           $max
     * @param array<string, string> $errors
     *
     * @return int<1, max>|null null si refusé
     */
    private static function integer(?string $value, int $default, int $max, string $field, string $message, array &$errors): ?int
    {
        if (null === $value) {
            return $default;
        }

        $integer = 1 === preg_match(self::INTEGER_PATTERN, $value)
            ? filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]])
            : false;

        if (false === $integer) {
            $errors[$field] = $message;

            return null;
        }

        return $integer;
    }

    /**
     * Début du jour dans le fuseau configuré.
     *
     * @param array<string, string> $errors
     *
     * @return \DateTimeImmutable|null null si absent ou refusé
     */
    private function day(?string $value, string $field, array &$errors): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        $day = 1 === preg_match(self::DATE_PATTERN, $value)
            ? \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value, $this->timezone)
            : false;

        // Un jour inexistant (2026-02-30) serait reporté au mois suivant : refusé
        if (false === $day || $day->format(self::DATE_FORMAT) !== $value) {
            $errors[$field] = 'This value should be a valid date in the YYYY-MM-DD format.';

            return null;
        }

        return $day;
    }
}
