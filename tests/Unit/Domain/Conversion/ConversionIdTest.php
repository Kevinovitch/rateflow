<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Conversion;

use App\Domain\Conversion\ConversionId;
use PHPUnit\Framework\TestCase;

final class ConversionIdTest extends TestCase
{
    public function testEqualsSameUuidWhateverTheCase(): void
    {
        $id = ConversionId::fromString('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91');

        self::assertTrue($id->equals(ConversionId::fromString('0B8F5A5E-6F0E-4D52-9A3C-2F1D6C7E8A91')));
        self::assertFalse($id->equals(ConversionId::fromString('5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37')));
    }

    public function testCastsToItsCanonicalForm(): void
    {
        $id = ConversionId::fromString('0B8F5A5E-6F0E-4D52-9A3C-2F1D6C7E8A91');

        self::assertSame('0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91', (string) $id);
        self::assertSame($id->toString(), (string) $id);
    }
}
