<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Fait accompli, publié sur le bus d'événements (docs/adr/0014-bus-de-commandes-et-d-evenements.md).
 *
 * Interface de marquage. Un événement est immuable et nommé au passé (ConversionPerformed).
 */
interface Event {}
