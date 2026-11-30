<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\User\Email;
use App\Domain\User\Exception\InvalidEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validEmails(): iterable
    {
        yield 'simple' => ['alice@example.com', 'alice@example.com'];
        yield 'majuscules' => ['Alice.Martin@Example.COM', 'alice.martin@example.com'];
        yield 'espaces de bord' => ["  alice@example.com\t\n", 'alice@example.com'];
        yield 'sous-adresse et sous-domaine' => ['alice+rates@mail.example.co.uk', 'alice+rates@mail.example.co.uk'];
    }

    #[DataProvider('validEmails')]
    public function testNormalizesValidEmail(string $value, string $expected): void
    {
        self::assertSame($expected, Email::fromString($value)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEmails(): iterable
    {
        yield 'vide' => [''];
        yield 'espaces seulement' => ['   '];
        yield 'sans arobase' => ['alice.example.com'];
        yield 'sans partie locale' => ['@example.com'];
        yield 'sans domaine' => ['alice@'];
        yield 'deux arobases' => ['alice@@example.com'];
        yield 'espace interne' => ['alice martin@example.com'];
    }

    #[DataProvider('invalidEmails')]
    public function testRejectsInvalidEmail(string $value): void
    {
        $this->expectException(InvalidEmail::class);
        $this->expectExceptionMessage(sprintf('"%s" is not a valid email address.', $value));

        Email::fromString($value);
    }

    public function testEqualsIgnoresCaseAndSurroundingSpaces(): void
    {
        $email = Email::fromString('alice@example.com');

        self::assertTrue($email->equals(Email::fromString(' ALICE@example.com ')));
        self::assertFalse($email->equals(Email::fromString('bob@example.com')));
    }
}
