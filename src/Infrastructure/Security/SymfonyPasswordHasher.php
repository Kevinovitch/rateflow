<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\User\HashedPassword;
use App\Domain\User\PasswordHasher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * PasswordHasher adossé au composant PasswordHasher de Symfony.
 *
 * Configuration : paramètre app.password_hasher (config/services.yaml), algorithme « auto »
 * (le meilleur disponible : argon2id avec sodium, bcrypt sinon), coûts minimaux en test.
 * Le Security bundle n'est pas nécessaire : la fabrique est utilisée directement.
 */
final readonly class SymfonyPasswordHasher implements PasswordHasher
{
    private PasswordHasherInterface $hasher;

    /**
     * @param array<string, mixed> $config options d'un hasher, au format de security.password_hashers
     */
    public function __construct(
        #[Autowire('%app.password_hasher%')]
        array $config,
    ) {
        $this->hasher = (new PasswordHasherFactory(['user' => $config]))->getPasswordHasher('user');
    }

    public function hash(#[\SensitiveParameter] string $plainPassword): HashedPassword
    {
        return HashedPassword::fromString($this->hasher->hash($plainPassword));
    }
}
