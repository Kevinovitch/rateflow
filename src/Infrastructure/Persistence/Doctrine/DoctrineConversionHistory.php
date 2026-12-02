<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Historique des conversions dans PostgreSQL via Doctrine ORM (mapping : Mapping/Conversion.orm.xml,
 * docs/adr/0015-historique-des-conversions-sur-evenement.md).
 *
 * Chaque enregistrement a sa propre transaction. En cas d'échec, Doctrine ferme le gestionnaire
 * d'entités : on le réinitialise avant de relancer l'exception, pour que la suite du processus
 * (requête en cours, worker) ne garde pas un gestionnaire inutilisable.
 */
final readonly class DoctrineConversionHistory implements ConversionHistory
{
    public function __construct(
        private ManagerRegistry $registry,
    ) {}

    public function nextIdentity(): ConversionId
    {
        return ConversionId::fromString(Uuid::v7()->toRfc4122());
    }

    public function record(Conversion $conversion): void
    {
        $manager = $this->manager();

        try {
            $manager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($conversion): void {
                $manager->persist($conversion);
                $manager->flush();
            });
        } catch (\Throwable $exception) {
            if (!$manager->isOpen()) {
                $this->registry->resetManager();
            }

            throw $exception;
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(Conversion::class);

        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('No Doctrine ORM entity manager maps %s.', Conversion::class));
        }

        return $manager;
    }
}
