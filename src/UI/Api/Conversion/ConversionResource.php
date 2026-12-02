<?php

declare(strict_types=1);

namespace App\UI\Api\Conversion;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Application\History\ConversionView;
use App\Application\History\ListConversions;
use App\Application\History\ListConversionsHandler;

/**
 * Conversion de l'historique de l'utilisateur authentifié (RFL-16) : GET /api/v1/conversions, en
 * lecture seule, paginée (docs/adr/0016-lecture-de-l-historique-des-conversions.md).
 *
 * Même approche que GET /api/v1/currencies (RFL-13) : un State Provider envoie la query sur le bus,
 * et les membres n'ont pas d'@id, aucune opération ne servant une conversion seule. La collection
 * garde le sien et sa vue Hydra (first, previous, next, last) ; totalItems compte toutes les pages.
 *
 * Le POST /api/v1/conversions (conversion d'un montant, RFL-14) reste le contrôleur
 * App\UI\Http\ConversionController : même chemin, méthodes distinctes, routes distinctes.
 *
 * La pagination n'est pas celle d'API Platform, qui répondrait 400 à page=0 et réduirait en silence
 * un itemsPerPage trop grand : ListConversionsHandler la fait et rend le total, le provider en tire
 * un paginateur. Les paramètres sont décrits ici pour la documentation seulement (constraints: []) :
 * le handler les valide et signale chaque paramètre refusé (422, une violation par paramètre).
 * from et to portent sur performedAt : sans propriété, API Platform les omettrait du gabarit de
 * recherche Hydra (search) de la collection.
 *
 * Protégée par l'access_control de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
#[ApiResource(
    shortName: 'Conversion',
    operations: [
        new GetCollection(
            uriTemplate: '/conversions',
            description: 'Lists the conversions of the authenticated user, most recent first.',
            // Pour la documentation (vue Hydra dans le schéma de réponse) : la pagination est faite par
            // ListConversionsHandler, le service de pagination d'API Platform n'est jamais appelé
            paginationEnabled: true,
            // page et itemsPerPage documentés ici, avec leurs vraies bornes : API Platform n'ajoute
            // pas les siens (itemsPerPage à partir de 0) quand l'opération décrit déjà ces noms
            openapi: new OpenApiOperation(parameters: [
                new OpenApiParameter(
                    ListConversions::PAGE,
                    'query',
                    'Page number, from 1.',
                    schema: ['type' => 'integer', 'minimum' => 1, 'default' => ListConversionsHandler::DEFAULT_PAGE],
                ),
                new OpenApiParameter(
                    ListConversions::ITEMS_PER_PAGE,
                    'query',
                    'Number of conversions per page.',
                    schema: [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => ListConversionsHandler::MAX_ITEMS_PER_PAGE,
                        'default' => ListConversionsHandler::DEFAULT_ITEMS_PER_PAGE,
                    ],
                ),
            ]),
            // Membres sans @id (voir ci-dessus) ; la collection garde le sien, /api/v1/conversions
            normalizationContext: ['gen_id' => false, 'force_iri_generation' => false],
            provider: ConversionCollectionProvider::class,
            parameters: [
                ListConversions::SOURCE => new QueryParameter(
                    schema: ['type' => 'string', 'example' => 'EUR'],
                    description: 'ISO 4217 code of the source currency (exact match).',
                    constraints: [],
                ),
                ListConversions::TARGET => new QueryParameter(
                    schema: ['type' => 'string', 'example' => 'USD'],
                    description: 'ISO 4217 code of the target currency (exact match).',
                    constraints: [],
                ),
                ListConversions::FROM => new QueryParameter(
                    property: 'performedAt',
                    schema: ['type' => 'string', 'format' => 'date', 'example' => '2026-11-01'],
                    description: 'First day included (YYYY-MM-DD), in the Europe/Paris time zone.',
                    constraints: [],
                ),
                ListConversions::TO => new QueryParameter(
                    property: 'performedAt',
                    schema: ['type' => 'string', 'format' => 'date', 'example' => '2026-11-15'],
                    description: 'Last day included (YYYY-MM-DD), in the Europe/Paris time zone; on or after "from".',
                    constraints: [],
                ),
            ],
        ),
    ],
)]
final readonly class ConversionResource
{
    public function __construct(
        /** Identifiant de la conversion (UUID). */
        #[ApiProperty(identifier: true, example: '019ad6a2-5c1e-7a3b-9f0d-3e2b1c4d5a6f')]
        public string $id,
        /** Montant converti, dans la devise source, à sa précision. */
        #[ApiProperty(example: '100.00')]
        public string $sourceAmount,
        /** Code ISO 4217 de la devise source. */
        #[ApiProperty(example: 'EUR')]
        public string $source,
        /** Montant obtenu, dans la devise cible, à sa précision. */
        #[ApiProperty(example: '108.50')]
        public string $convertedAmount,
        /** Code ISO 4217 de la devise cible. */
        #[ApiProperty(example: 'USD')]
        public string $target,
        /** Taux appliqué, décimal exact en chaîne : 1 unité source vaut rate unités cibles. */
        #[ApiProperty(example: '1.085')]
        public string $rate,
        /** Date du taux (YYYY-MM-DD). */
        #[ApiProperty(example: '2026-12-01')]
        public string $rateDate,
        /** Instant de la conversion, ISO 8601 en UTC. */
        #[ApiProperty(example: '2026-12-02T09:15:42+00:00')]
        public string $performedAt,
    ) {}

    public static function fromView(ConversionView $view): self
    {
        return new self(
            $view->id,
            $view->sourceAmount,
            $view->source,
            $view->convertedAmount,
            $view->target,
            $view->rate,
            $view->rateDate,
            $view->performedAt,
        );
    }
}
