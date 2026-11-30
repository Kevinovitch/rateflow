<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Racine de toutes les exceptions métier levées par le Domain.
 *
 * Partagée par tous les modules du domaine (d'où src/Domain/Exception et non src/Domain/Money/Exception) :
 * la couche UI peut traduire toute la famille en une seule règle, sans que le Domain connaisse HTTP.
 *
 * Étend \RuntimeException plutôt que \DomainException (SPL, sous-classe de \LogicException) :
 * ces erreurs viennent des données reçues, pas d'un bug de programmation.
 */
abstract class DomainException extends \RuntimeException {}
