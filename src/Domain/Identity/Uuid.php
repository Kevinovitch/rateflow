<?php

declare(strict_types=1);

namespace App\Domain\Identity;

use App\Domain\Identity\Exception\InvalidIdentifier;

/**
 * Validation commune des identifiants UUID du domaine (UserId, ConversionId...).
 *
 * Accepte un UUID RFC 9562 de version 1 à 8 et de variante RFC (8, 9, a ou b), en minuscules
 * ou en majuscules ; le renvoie en minuscules, forme canonique, pour que deux saisies
 * du même UUID donnent des identifiants égaux. Le UUID nul est refusé.
 */
final class Uuid
{
    private const string PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /**
     * Empêche l'instanciation : classe utilitaire, uniquement des méthodes statiques.
     *
     * @codeCoverageIgnore jamais appelé, par construction
     */
    private function __construct() {}

    /**
     * @param string $identifierName nom du type d'identifiant, pour le message d'erreur
     *
     * @throws InvalidIdentifier
     */
    public static function canonical(string $value, string $identifierName): string
    {
        $canonical = strtolower($value);

        if (1 !== preg_match(self::PATTERN, $canonical)) {
            throw InvalidIdentifier::notAUuid($identifierName, $value);
        }

        return $canonical;
    }
}
