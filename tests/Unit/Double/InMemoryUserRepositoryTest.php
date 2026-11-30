<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\User\UserRepository;
use App\Tests\Contract\UserRepositoryContractTest;
use App\Tests\Double\InMemoryUserRepository;

final class InMemoryUserRepositoryTest extends UserRepositoryContractTest
{
    protected function createRepository(): UserRepository
    {
        return new InMemoryUserRepository();
    }
}
