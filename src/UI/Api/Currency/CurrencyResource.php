<?php

declare(strict_types=1);

namespace App\UI\Api\Currency;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use App\Application\Currency\CurrencyView;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Devise proposée à la conversion (RFL-13) : GET /api/v1/currencies, en lecture seule.
 *
 * Liste complète, sans pagination (une trentaine de devises). Les devises n'ont pas d'@id : aucune
 * opération ne sert une devise seule, et l'IRI que générerait API Platform (/api/v1/currencies/{code})
 * répondrait 404. On n'annonce pas une ressource qui n'existe pas (comme l'absence de Location, RFL-8) :
 * gen_id à false décrit des membres sans @id dans le schéma OpenAPI, force_iri_generation à false les
 * normalise ainsi en JSON-LD (ApiPlatform\JsonLd\Serializer\ItemNormalizer). Le paramètre « search » filtre sur le
 * code ou le nom ; au-delà de 50 caractères, API Platform répond 422 avec une violation ciblant
 * « search ». Protégée par l'access_control de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
#[ApiResource(
    shortName: 'Currency',
    operations: [
        new GetCollection(
            uriTemplate: '/currencies',
            description: 'Lists the currencies available for conversion, sorted by code.',
            paginationEnabled: false,
            // Membres sans @id (voir ci-dessus) ; la collection garde le sien, /api/v1/currencies
            normalizationContext: ['gen_id' => false, 'force_iri_generation' => false],
            provider: CurrencyCollectionProvider::class,
            parameters: [
                'search' => new QueryParameter(
                    schema: ['type' => 'string', 'maxLength' => self::SEARCH_MAX_LENGTH],
                    description: 'Case-insensitive text searched in the currency code or name.',
                    constraints: [new Assert\Length(max: self::SEARCH_MAX_LENGTH)],
                ),
            ],
        ),
    ],
)]
final readonly class CurrencyResource
{
    public const int SEARCH_MAX_LENGTH = 50;

    public function __construct(
        /** Code ISO 4217, par exemple « USD ». */
        #[ApiProperty(identifier: true, example: 'USD')]
        public string $code,
        /** Nom usuel, en anglais, par exemple « United States Dollar ». */
        #[ApiProperty(example: 'United States Dollar')]
        public string $name,
    ) {}

    public static function fromView(CurrencyView $view): self
    {
        return new self($view->code, $view->name);
    }
}
