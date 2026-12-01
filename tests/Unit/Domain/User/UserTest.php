<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testRegisterKeepsGivenData(): void
    {
        $id = UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91');
        $email = Email::fromString('alice@example.com');
        $password = HashedPassword::fromString('$2y$13$abcdefghijklmnopqrstuuJ7h2bH0lQyC1n9QeN0cYqjF2xWm5x3e');
        $at = new \DateTimeImmutable('2026-12-01 10:00:00');

        $user = User::register($id, $email, $password, $at);

        self::assertSame($id, $user->id());
        self::assertSame($email, $user->email());
        self::assertSame($password, $user->password());
        self::assertSame($at, $user->createdAt());
    }
}
