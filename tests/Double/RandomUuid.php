<?php

declare(strict_types=1);

namespace App\Tests\Double;

/**
 * UUID version 4 (RFC 9562) tiré de random_bytes, sans dépendance.
 */
final class RandomUuid
{
    /**
     * Empêche l'instanciation : classe utilitaire, uniquement des méthodes statiques.
     *
     * @codeCoverageIgnore jamais appelé, par construction
     */
    private function __construct() {}

    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40); // version 4
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80); // variante RFC

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
