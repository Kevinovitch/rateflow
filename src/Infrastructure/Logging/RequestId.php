<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Identifiant de corrélation de la requête HTTP en cours (RFL-24, docs/adr/0019-journaux-json-et-correlation.md).
 *
 * Posé par RequestIdListener au début de la requête principale, lu par RequestIdProcessor pour chaque
 * ligne de journal et renvoyé dans l'en-tête X-Request-Id de la réponse. Vide hors requête HTTP
 * (commandes) ; remis à zéro entre deux requêtes d'un même processus (services_resetter).
 */
final class RequestId implements ResetInterface
{
    public const string HEADER = 'X-Request-Id';

    /**
     * Identifiant reçu accepté tel quel : lettres, chiffres, « . », « _ » et « - », 1 à 128 caractères,
     * commençant par une lettre ou un chiffre. Il est recopié dans les journaux et dans la réponse :
     * ni espace, ni guillemet, ni caractère de contrôle.
     */
    private const string ACCEPTED = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D';

    private ?string $value = null;

    /**
     * Reprend l'identifiant reçu s'il est valide, sinon en génère un (UUID v4).
     */
    public function start(?string $received): string
    {
        $this->value = null !== $received && 1 === preg_match(self::ACCEPTED, $received)
            ? $received
            : Uuid::v4()->toRfc4122();

        return $this->value;
    }

    public function current(): ?string
    {
        return $this->value;
    }

    public function reset(): void
    {
        $this->value = null;
    }
}
