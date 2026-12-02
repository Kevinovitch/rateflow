<?php

declare(strict_types=1);

namespace App\Domain\Favorite\Exception;

use App\Domain\Exception\DomainException;
use App\Domain\Money\Currency;

/**
 * Un utilisateur n'a qu'une fois la même paire en favori (RFL-30).
 */
final class FavoritePairAlreadyAdded extends DomainException
{
    public static function forPair(Currency $source, Currency $target, ?\Throwable $previous = null): self
    {
        return new self(
            sprintf('The pair %s → %s is already in your favorites.', $source->code(), $target->code()),
            previous: $previous,
        );
    }
}
