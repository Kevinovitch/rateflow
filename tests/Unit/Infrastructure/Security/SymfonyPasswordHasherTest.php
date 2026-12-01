<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Infrastructure\Security\SymfonyPasswordHasher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

final class SymfonyPasswordHasherTest extends TestCase
{
    private const string PASSWORD = 'correct-Horse-battery-42';

    public function testHashIsSaltedAndVerifiable(): void
    {
        // Coûts minimaux, comme en environnement de test (config/services.yaml)
        $hasher = new SymfonyPasswordHasher(['algorithm' => 'auto', 'cost' => 4, 'time_cost' => 3, 'memory_cost' => 10]);

        $first = $hasher->hash(self::PASSWORD)->toString();
        $second = $hasher->hash(self::PASSWORD)->toString();

        self::assertStringNotContainsString(self::PASSWORD, $first);
        self::assertNotSame($first, $second);
        $verifier = new NativePasswordHasher();
        self::assertTrue($verifier->verify($first, self::PASSWORD));
        self::assertFalse($verifier->verify($first, 'wrong-Password-42'));
    }
}
