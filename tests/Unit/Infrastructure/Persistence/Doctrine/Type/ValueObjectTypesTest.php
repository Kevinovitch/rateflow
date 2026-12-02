<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Persistence\Doctrine\Type;

use App\Domain\Favorite\FavoritePairId;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\UserId;
use App\Infrastructure\Persistence\Doctrine\Type\EmailType;
use App\Infrastructure\Persistence\Doctrine\Type\FavoritePairIdType;
use App\Infrastructure\Persistence\Doctrine\Type\HashedPasswordType;
use App\Infrastructure\Persistence\Doctrine\Type\UserIdType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValueObjectTypesTest extends TestCase
{
    /**
     * @return iterable<string, array{Type, object, string}>
     */
    public static function valueObjects(): iterable
    {
        yield 'user_id' => [new UserIdType(), UserId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'), '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'];
        yield 'email' => [new EmailType(), Email::fromString('alice@example.com'), 'alice@example.com'];
        yield 'hashed_password' => [new HashedPasswordType(), HashedPassword::fromString('$2y$04$hash'), '$2y$04$hash'];
        yield 'favorite_pair_id' => [new FavoritePairIdType(), FavoritePairId::fromString('0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e9f'), '0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e9f'];
    }

    #[DataProvider('valueObjects')]
    public function testConvertsBothWays(Type $type, object $value, string $databaseValue): void
    {
        $platform = new PostgreSQLPlatform();

        self::assertSame($databaseValue, $type->convertToDatabaseValue($value, $platform));
        self::assertEquals($value, $type->convertToPHPValue($databaseValue, $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
        self::assertNull($type->convertToPHPValue(null, $platform));
    }

    /**
     * @return iterable<string, array{Type, mixed}>
     */
    public static function invalidDatabaseValues(): iterable
    {
        yield 'user_id malformé' => [new UserIdType(), 'not-a-uuid'];
        yield 'user_id non textuel' => [new UserIdType(), 42];
        yield 'email malformée' => [new EmailType(), 'not-an-email'];
        yield 'empreinte vide' => [new HashedPasswordType(), ''];
        yield 'favorite_pair_id malformé' => [new FavoritePairIdType(), 'not-a-uuid'];
        yield 'favorite_pair_id non textuel' => [new FavoritePairIdType(), 42];
    }

    #[DataProvider('invalidDatabaseValues')]
    public function testRejectsInvalidDatabaseValue(Type $type, mixed $value): void
    {
        $this->expectException(ConversionException::class);

        $type->convertToPHPValue($value, new PostgreSQLPlatform());
    }

    /**
     * @return iterable<string, array{Type}>
     */
    public static function types(): iterable
    {
        yield 'user_id' => [new UserIdType()];
        yield 'email' => [new EmailType()];
        yield 'hashed_password' => [new HashedPasswordType()];
        yield 'favorite_pair_id' => [new FavoritePairIdType()];
    }

    #[DataProvider('types')]
    public function testRejectsRawStringOnWrite(Type $type): void
    {
        $this->expectException(ConversionException::class);

        $type->convertToDatabaseValue('raw', new PostgreSQLPlatform());
    }
}
