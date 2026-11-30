<?php

declare(strict_types=1);

namespace App\Application\Health;

/**
 * Vérifie qu'une dépendance nécessaire au service est joignable.
 */
interface HealthCheck
{
    /**
     * Nom stable de la dépendance vérifiée, exposé tel quel par la sonde.
     */
    public function name(): string;

    /**
     * Ne lève jamais d'exception : tout échec, y compris un délai dépassé, renvoie false.
     */
    public function check(): bool;
}
