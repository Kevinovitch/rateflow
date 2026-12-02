<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\Favorite\FavoritePairRepository;
use App\Tests\Contract\FavoritePairRepositoryContractTest;
use App\Tests\Double\InMemoryFavoritePairRepository;

final class InMemoryFavoritePairRepositoryTest extends FavoritePairRepositoryContractTest
{
    protected function createRepository(): FavoritePairRepository
    {
        return new InMemoryFavoritePairRepository();
    }
}
