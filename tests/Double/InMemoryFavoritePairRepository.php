<?php

declare(strict_types=1);

namespace App\Tests\Double;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Favorite\FavoritePairId;
use App\Domain\Favorite\FavoritePairRepository;
use App\Domain\User\UserId;

final class InMemoryFavoritePairRepository implements FavoritePairRepository
{
    /** @var list<FavoritePair> dans l'ordre d'ajout */
    private array $pairs = [];

    public function nextIdentity(): FavoritePairId
    {
        return FavoritePairId::fromString(RandomUuid::v4());
    }

    public function add(FavoritePair $pair): void
    {
        foreach ($this->pairs as $added) {
            if ($added->isSamePairAs($pair)) {
                throw FavoritePairAlreadyAdded::forPair($pair->source(), $pair->target());
            }
        }

        $this->pairs[] = $pair;
    }

    public function ofUser(UserId $userId): array
    {
        $pairs = array_values(array_filter(
            $this->pairs,
            static fn(FavoritePair $pair): bool => $pair->userId()->equals($userId),
        ));
        usort(
            $pairs,
            static fn(FavoritePair $a, FavoritePair $b): int => [$a->source()->code(), $a->target()->code()] <=> [$b->source()->code(), $b->target()->code()],
        );

        return $pairs;
    }
}
