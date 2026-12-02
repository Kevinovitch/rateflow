<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Favorite\FavoritePairId;
use App\Domain\Favorite\FavoritePairRepository;
use App\Domain\User\UserId;
use App\Infrastructure\Persistence\Doctrine\Type\UserIdType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Paires favorites dans PostgreSQL via Doctrine ORM (mapping : FavoriteMapping/FavoritePair.orm.xml, RFL-30).
 *
 * Aucune vérification préalable du doublon : la contrainte d'unicité (user_id, source_currency,
 * target_currency) le refuse, y compris entre deux requêtes simultanées, et sa violation est
 * traduite en FavoritePairAlreadyAdded. Après une violation, Doctrine ferme le gestionnaire
 * d'entités : on le réinitialise, et il est demandé au registre à chaque appel.
 */
final readonly class DoctrineFavoritePairRepository implements FavoritePairRepository
{
    private const string PAIR_UNIQUE_CONSTRAINT = 'favorite_pairs_user_source_target_unique';

    public function __construct(
        private ManagerRegistry $registry,
    ) {}

    public function nextIdentity(): FavoritePairId
    {
        return FavoritePairId::fromString(Uuid::v7()->toRfc4122());
    }

    public function add(FavoritePair $pair): void
    {
        $manager = $this->manager();

        try {
            $manager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($pair): void {
                $manager->persist($pair);
                $manager->flush();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $this->registry->resetManager();

            if (!str_contains($exception->getMessage(), self::PAIR_UNIQUE_CONSTRAINT)) {
                throw $exception;
            }

            throw FavoritePairAlreadyAdded::forPair($pair->source(), $pair->target(), $exception);
        }
    }

    public function ofUser(UserId $userId): array
    {
        /** @var list<FavoritePair> $pairs */
        $pairs = $this->manager()->createQueryBuilder()
            ->select('f')
            ->from(FavoritePair::class, 'f')
            ->where('f.userId = :userId')
            ->setParameter('userId', $userId, UserIdType::NAME)
            ->orderBy('f.source', 'ASC')
            ->addOrderBy('f.target', 'ASC')
            ->getQuery()
            ->getResult();

        return $pairs;
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(FavoritePair::class);

        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('No Doctrine ORM entity manager maps %s.', FavoritePair::class));
        }

        return $manager;
    }
}
