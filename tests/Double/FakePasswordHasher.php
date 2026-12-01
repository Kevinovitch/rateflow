<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\User\HashedPassword;
use App\Domain\User\PasswordHasher;

/**
 * Empreinte lisible et déterministe, pour vérifier qu'un cas d'usage passe bien par le hasher.
 * Aucune valeur cryptographique : jamais utilisé hors des tests.
 */
final class FakePasswordHasher implements PasswordHasher
{
    public const string PREFIX = 'fake-hash:';

    /** @var list<string> mots de passe reçus, dans l'ordre */
    public array $hashed = [];

    public function hash(#[\SensitiveParameter] string $plainPassword): HashedPassword
    {
        $this->hashed[] = $plainPassword;

        return HashedPassword::fromString(self::PREFIX . strrev($plainPassword));
    }
}
