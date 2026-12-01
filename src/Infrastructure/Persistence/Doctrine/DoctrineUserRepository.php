<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Domain\User\UserRepository;
use App\Infrastructure\Persistence\Doctrine\Type\EmailType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * Utilisateurs enregistrés dans PostgreSQL via Doctrine ORM (mapping : Mapping/User.orm.xml).
 *
 * Le gestionnaire d'entités est demandé au registre à chaque appel : après une violation
 * de contrainte, Doctrine le ferme et on le réinitialise, sans garder de référence périmée.
 */
final readonly class DoctrineUserRepository implements UserRepository
{
    private const string EMAIL_UNIQUE_CONSTRAINT = 'users_email_unique';

    public function __construct(
        private ManagerRegistry $registry,
    ) {}

    public function nextIdentity(): UserId
    {
        return UserId::fromString(Uuid::v7()->toRfc4122());
    }

    public function save(User $user): void
    {
        $manager = $this->manager();

        try {
            $manager->wrapInTransaction(static function (EntityManagerInterface $manager) use ($user): void {
                $current = $manager->find(User::class, $user->id());

                // User est immuable : « remplacer » un utilisateur enregistré, c'est supprimer
                // l'ancienne ligne puis insérer la nouvelle, en deux flush (Doctrine exécute
                // les insertions avant les suppressions au sein d'un même flush).
                if (null !== $current && $current !== $user) {
                    $manager->remove($current);
                    $manager->flush();
                }

                $manager->persist($user);
                $manager->flush();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $this->registry->resetManager();

            if (!str_contains($exception->getMessage(), self::EMAIL_UNIQUE_CONSTRAINT)) {
                throw $exception;
            }

            throw EmailAlreadyUsed::byAnotherUser($user->email(), $exception);
        }
    }

    public function ofId(UserId $id): ?User
    {
        return $this->manager()->find(User::class, $id);
    }

    public function ofEmail(Email $email): ?User
    {
        return $this->manager()->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    public function existsByEmail(Email $email): bool
    {
        return null !== $this->manager()->createQueryBuilder()
            ->select('1')
            ->from(User::class, 'u')
            ->where('u.email = :email')
            ->setParameter('email', $email, EmailType::NAME)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManagerForClass(User::class);

        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('No Doctrine ORM entity manager maps %s.', User::class));
        }

        return $manager;
    }
}
