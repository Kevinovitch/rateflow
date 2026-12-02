<?php

declare(strict_types=1);

namespace App\UI\Web\Form;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Données du formulaire de conversion du front (RFL-27).
 *
 * Trois chaînes, comme ConvertCurrencyCommand : le montant n'est jamais un nombre (aucun float).
 * Seule la présence est vérifiée ici ; format, précision, plafond et devises proposées le sont par le
 * cas d'usage (ConvertCurrencyHandler), partagé avec l'API.
 */
final class ConversionData
{
    #[Assert\NotBlank(normalizer: 'trim')]
    public string $amount = '';

    #[Assert\NotBlank]
    public string $source = 'EUR';

    #[Assert\NotBlank]
    public string $target = 'USD';
}
