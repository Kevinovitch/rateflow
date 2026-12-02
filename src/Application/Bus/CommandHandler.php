<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Handler d'une Command, invocable avec elle (__invoke(LaCommande $command)).
 *
 * Interface de marquage : config/services.yaml enregistre ses implémentations sur le command.bus,
 * l'Application ne portant aucun attribut Symfony (deptrac.yaml).
 */
interface CommandHandler {}
