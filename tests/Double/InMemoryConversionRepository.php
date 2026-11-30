<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionId;
use App\Domain\Conversion\ConversionRepository;
use App\Domain\User\UserId;

final class InMemoryConversionRepository implements ConversionRepository
{
    /** @var array<string, Conversion> indexées par identifiant */
    private array $conversions = [];

    public function nextIdentity(): ConversionId
    {
        return ConversionId::fromString(RandomUuid::v4());
    }

    public function save(Conversion $conversion): void
    {
        $this->conversions[$conversion->id()->toString()] = $conversion;
    }

    public function ofUser(UserId $userId): array
    {
        $conversions = array_values(array_filter(
            $this->conversions,
            static fn(Conversion $conversion): bool => $conversion->userId()->equals($userId),
        ));

        usort(
            $conversions,
            static fn(Conversion $a, Conversion $b): int => $b->occurredAt() <=> $a->occurredAt(),
        );

        return $conversions;
    }
}
