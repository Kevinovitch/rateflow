<?php

declare(strict_types=1);

namespace App\Application\Bus;

/**
 * Handler d'une Query, invocable avec elle (__invoke(LaQuery $query)).
 *
 * Interface de marquage : config/services.yaml enregistre ses implémentations sur le query.bus,
 * l'Application ne portant aucun attribut Symfony (deptrac.yaml).
 */
interface QueryHandler {}
