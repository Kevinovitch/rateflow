<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\User\Email;
use App\Domain\User\Exception\EmailAlreadyUsed;
use PHPUnit\Framework\TestCase;

final class EmailAlreadyUsedTest extends TestCase
{
    public function testNamesTheNormalizedEmailAndKeepsTheCause(): void
    {
        $cause = new \RuntimeException('unique violation');

        $exception = EmailAlreadyUsed::byAnotherUser(Email::fromString('Alice@Example.com'), $cause);

        self::assertSame('The email address "alice@example.com" is already used.', $exception->getMessage());
        self::assertSame($cause, $exception->getPrevious());
    }
}
