<?php

declare(strict_types=1);

namespace App\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps de POST /api/v1/favorites (RFL-30).
 *
 * Les valeurs par défaut transforment un champ absent en violation NotBlank (422 ciblant le champ) ;
 * une valeur qui n'est pas une chaîne est refusée par MapRequestPayload. Le reste (codes ISO 4217,
 * devises distinctes) est vérifié par le handler de la commande.
 */
final readonly class FavoritePairRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $source = '',
        #[Assert\NotBlank]
        public string $target = '',
    ) {}
}
