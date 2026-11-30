<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\Conversion\ConversionRepository;
use App\Tests\Contract\ConversionRepositoryContractTest;
use App\Tests\Double\InMemoryConversionRepository;

final class InMemoryConversionRepositoryTest extends ConversionRepositoryContractTest
{
    protected function createRepository(): ConversionRepository
    {
        return new InMemoryConversionRepository();
    }
}
