<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Écouteur d'un Event, invocable avec lui (__invoke(LEvenement $event)).
 *
 * Interface de marquage : config/services.yaml enregistre ses implémentations sur l'event.bus,
 * l'Application ne portant aucun attribut Symfony (deptrac.yaml).
 */
interface EventHandler {}
