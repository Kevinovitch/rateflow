<?php

declare(strict_types=1);

namespace App\Application\History;

use App\Application\Bus\Query;

/**
 * Page de l'historique des conversions de l'utilisateur authentifié (GET /api/v1/conversions, RFL-16).
 *
 * L'utilisateur est celui du token, jamais un paramètre de la requête. Les autres valeurs sont celles
 * reçues, en chaînes, pas encore validées : le handler les vérifie et signale chaque champ refusé
 * (InvalidHistoryQuery). null : paramètre absent, valeur par défaut ou pas de filtre.
 *
 * @implements Query<ConversionHistoryPage>
 */
final readonly class ListConversions implements Query
{
    public const string PAGE = 'page';
    public const string ITEMS_PER_PAGE = 'itemsPerPage';
    public const string SOURCE = 'source';
    public const string TARGET = 'target';
    public const string FROM = 'from';
    public const string TO = 'to';

    // Bornes de la pagination, appliquées par ListConversionsHandler
    public const int DEFAULT_PAGE = 1;
    public const int DEFAULT_ITEMS_PER_PAGE = 30;
    public const int MAX_ITEMS_PER_PAGE = 100;

    /**
     * @param string      $userEmail    identifiant de connexion de l'utilisateur authentifié
     * @param string|null $page         numéro de page, à partir de 1
     * @param string|null $itemsPerPage nombre de conversions par page
     * @param string|null $source       code ISO 4217 de la devise source
     * @param string|null $target       code ISO 4217 de la devise cible
     * @param string|null $from         premier jour retenu, YYYY-MM-DD, inclus
     * @param string|null $to           dernier jour retenu, YYYY-MM-DD, inclus
     */
    public function __construct(
        public string $userEmail,
        public ?string $page = null,
        public ?string $itemsPerPage = null,
        public ?string $source = null,
        public ?string $target = null,
        public ?string $from = null,
        public ?string $to = null,
    ) {}
}
