<?php

declare(strict_types=1);

namespace App\UI\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps de POST /api/v1/conversions.
 *
 * Trois chaînes : un montant envoyé en nombre JSON (100, 100.5) est refusé par MapRequestPayload
 * (422, « This value should be of type string. », ciblant amount) ; un float perdrait la précision
 * avant même d'atteindre le domaine. Les valeurs par défaut transforment un champ absent en
 * violation NotBlank. Le reste (format, précision, plafond, devises proposées) est vérifié par
 * le handler de la commande.
 */
final readonly class ConversionRequest
{
    public function __construct(
        #[Assert\NotBlank]
        public string $amount = '',
        #[Assert\NotBlank]
        public string $source = '',
        #[Assert\NotBlank]
        public string $target = '',
    ) {}
}
