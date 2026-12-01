<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\User\Exception\InvalidPasswordHash;
use App\Domain\User\HashedPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HashedPasswordTest extends TestCase
{
    public function testKeepsHashAsIs(): void
    {
        $hash = ' $argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA ';

        self::assertSame($hash, HashedPassword::fromString($hash)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankHashes(): iterable
    {
        yield 'vide' => [''];
        yield 'espaces seulement' => [" \t\n"];
    }

    #[DataProvider('blankHashes')]
    public function testRejectsBlankHash(string $hash): void
    {
        $this->expectException(InvalidPasswordHash::class);
        $this->expectExceptionMessage('A password hash cannot be empty.');

        HashedPassword::fromString($hash);
    }
}
