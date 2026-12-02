<?php

declare(strict_types=1);

namespace App\Application\Conversion;

use App\Application\Bus\Command;

/**
 * Conversion d'un montant d'une devise vers une autre (POST /api/v1/conversions, RFL-14).
 *
 * Les valeurs sont celles reçues, en chaînes, pas encore validées : le handler les vérifie et
 * signale chaque champ refusé (InvalidConversionInput). Aucun float : le montant est une chaîne décimale.
 *
 * @implements Command<ConversionResult>
 */
final readonly class ConvertCurrencyCommand implements Command
{
    public const string AMOUNT = 'amount';
    public const string SOURCE = 'source';
    public const string TARGET = 'target';

    /**
     * @param string $userEmail identifiant de connexion de l'utilisateur authentifié
     * @param string $amount    montant décimal dans la devise source, par exemple « 100 » ou « 12.50 »
     * @param string $source    code ISO 4217 de la devise source
     * @param string $target    code ISO 4217 de la devise cible
     */
    public function __construct(
        public string $userEmail,
        public string $amount,
        public string $source,
        public string $target,
    ) {}
}
