<?php

declare(strict_types=1);

namespace App\Domain\Conversion;

use App\Domain\User\UserId;

/**
 * Historique des conversions effectuées.
 */
interface ConversionRepository
{
    /**
     * Fournit un identifiant jamais attribué, pour une conversion pas encore enregistrée.
     */
    public function nextIdentity(): ConversionId;

    /**
     * Ajoute la conversion, ou remplace celle qui porte le même identifiant.
     */
    public function save(Conversion $conversion): void;

    /**
     * Conversions de cet utilisateur, de la plus récente à la plus ancienne (occurredAt décroissant).
     * L'ordre de deux conversions au même instant n'est pas garanti.
     *
     * @return list<Conversion> liste vide si l'utilisateur n'a rien converti
     */
    public function ofUser(UserId $userId): array;
}
