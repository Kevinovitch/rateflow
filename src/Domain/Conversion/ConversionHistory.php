<?php

declare(strict_types=1);

namespace App\Domain\Conversion;

/**
 * Historique des conversions effectuées par les utilisateurs (docs/adr/0015-historique-des-conversions-sur-evenement.md).
 *
 * Journal en ajout seul : une conversion enregistrée n'est ni modifiée ni remplacée. La lecture
 * de l'historique a son propre port, côté lecture : App\Application\History\ConversionHistoryReader
 * (RFL-16, docs/adr/0016-lecture-de-l-historique-des-conversions.md).
 */
interface ConversionHistory
{
    /**
     * Fournit un identifiant jamais attribué, pour une conversion pas encore enregistrée.
     */
    public function nextIdentity(): ConversionId;

    /**
     * Ajoute la conversion à l'historique, à l'identique : montants, devises et taux relus sans perte.
     * Chaque conversion n'est enregistrée qu'une fois, sous un identifiant donné par nextIdentity().
     */
    public function record(Conversion $conversion): void;
}
