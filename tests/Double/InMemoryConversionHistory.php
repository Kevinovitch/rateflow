<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;

final class InMemoryConversionHistory implements ConversionHistory
{
    /** @var list<Conversion> dans l'ordre d'enregistrement */
    public array $recorded = [];

    public function nextIdentity(): ConversionId
    {
        return ConversionId::fromString(RandomUuid::v4());
    }

    public function record(Conversion $conversion): void
    {
        $this->recorded[] = $conversion;
    }

    /**
     * Lecture réservée aux tests : le port n'en a pas.
     */
    public function ofId(ConversionId $id): ?Conversion
    {
        foreach ($this->recorded as $conversion) {
            if ($conversion->id()->equals($id)) {
                return $conversion;
            }
        }

        return null;
    }
}
