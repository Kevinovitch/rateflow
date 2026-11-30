<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidPasswordHash;
use App\Domain\User\User;
use App\Domain\User\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    private const string HASH = '$2y$13$abcdefghijklmnopqrstuuJ7h2bH0lQyC1n9QeN0cYqjF2xWm5x3e';

    public function testRegisterKeepsGivenData(): void
    {
        $id = UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91');
        $email = Email::fromString('alice@example.com');

        $user = User::register($id, $email, self::HASH);

        self::assertSame($id, $user->id());
        self::assertSame($email, $user->email());
        self::assertSame(self::HASH, $user->passwordHash());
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
    public function testRejectsBlankPasswordHash(string $hash): void
    {
        $this->expectException(InvalidPasswordHash::class);
        $this->expectExceptionMessage('A password hash cannot be empty.');

        User::register(
            UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'),
            Email::fromString('alice@example.com'),
            $hash,
        );
    }
}
