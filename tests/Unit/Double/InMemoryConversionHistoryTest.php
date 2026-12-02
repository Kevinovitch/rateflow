<?php

declare(strict_types=1);

namespace App\Tests\Unit\Double;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use App\Tests\Contract\ConversionHistoryContractTest;
use App\Tests\Double\InMemoryConversionHistory;

final class InMemoryConversionHistoryTest extends ConversionHistoryContractTest
{
    private InMemoryConversionHistory $history;

    protected function createHistory(): ConversionHistory
    {
        return $this->history = new InMemoryConversionHistory();
    }

    protected function recorded(ConversionId $id): ?Conversion
    {
        return $this->history->ofId($id);
    }
}
