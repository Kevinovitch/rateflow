<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Identity;

use App\Domain\Conversion\ConversionId;
use App\Domain\Identity\Exception\InvalidIdentifier;
use App\Domain\User\UserId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validation UUID partagée, vérifiée au travers des deux identifiants qui l'utilisent.
 */
final class UuidTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validUuids(): iterable
    {
        yield 'v4' => ['0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91', '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'];
        yield 'v7' => ['01936f2a-7b3c-7d4e-b5f6-a7b8c9d0e1f2', '01936f2a-7b3c-7d4e-b5f6-a7b8c9d0e1f2'];
        yield 'v1' => ['6ba7b810-9dad-11d1-80b4-00c04fd430c8', '6ba7b810-9dad-11d1-80b4-00c04fd430c8'];
        yield 'majuscules, mises en minuscules' => ['0B8F5A5E-6F0E-4D52-9A3C-2F1D6C7E8A91', '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91'];
    }

    #[DataProvider('validUuids')]
    public function testAcceptsValidUuid(string $value, string $expected): void
    {
        self::assertSame($expected, UserId::fromString($value)->toString());
        self::assertSame($expected, ConversionId::fromString($value)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUuids(): iterable
    {
        yield 'vide' => [''];
        yield 'texte' => ['not-a-uuid'];
        yield 'sans tirets' => ['0b8f5a5e6f0e4d529a3c2f1d6c7e8a91'];
        yield 'accolades' => ['{0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91}'];
        yield 'espaces' => [' 0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91 '];
        yield 'retour à la ligne final' => ["0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91\n"];
        yield 'caractère non hexadécimal' => ['0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a9g'];
        yield 'trop court' => ['0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a9'];
        yield 'UUID nul' => ['00000000-0000-0000-0000-000000000000'];
        yield 'version 9' => ['0b8f5a5e-6f0e-9d52-9a3c-2f1d6c7e8a91'];
        yield 'variante NCS' => ['0b8f5a5e-6f0e-4d52-7a3c-2f1d6c7e8a91'];
    }

    #[DataProvider('invalidUuids')]
    public function testUserIdRejectsInvalidUuid(string $value): void
    {
        $this->expectException(InvalidIdentifier::class);
        $this->expectExceptionMessage(sprintf('UserId "%s" is not a valid UUID.', $value));

        UserId::fromString($value);
    }

    #[DataProvider('invalidUuids')]
    public function testConversionIdRejectsInvalidUuid(string $value): void
    {
        $this->expectException(InvalidIdentifier::class);
        $this->expectExceptionMessage(sprintf('ConversionId "%s" is not a valid UUID.', $value));

        ConversionId::fromString($value);
    }
}
