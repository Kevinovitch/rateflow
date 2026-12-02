<?php

declare(strict_types=1);

namespace App\Domain\Favorite;

use App\Domain\Favorite\Exception\SameCurrencyPair;
use App\Domain\Money\Currency;
use App\Domain\User\UserId;

/**
 * Paire de devises (source → cible) mise en favori par un utilisateur (RFL-30).
 *
 * Les deux devises sont des Currency, donc des codes ISO 4217 en circulation, et distinctes : une
 * paire EUR → EUR n'a pas de sens. Le sens compte : EUR → USD et USD → EUR sont deux paires.
 * Un utilisateur n'a qu'une fois la même paire en favori (FavoritePairRepository).
 *
 * Non déclarée final : Doctrine ORM génère pour chaque entité un proxy qui en hérite
 * (docs/adr/0008-doctrine-orm-mapping-xml.md). Elle n'est pas faite pour être étendue.
 *
 * @final
 */
class FavoritePair
{
    private function __construct(
        private readonly FavoritePairId $id,
        private readonly UserId $userId,
        private readonly Currency $source,
        private readonly Currency $target,
    ) {}

    /**
     * @throws SameCurrencyPair si la source et la cible sont la même devise
     */
    public static function add(FavoritePairId $id, UserId $userId, Currency $source, Currency $target): self
    {
        if ($source->equals($target)) {
            throw SameCurrencyPair::of($source);
        }

        return new self($id, $userId, $source, $target);
    }

    public function id(): FavoritePairId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function source(): Currency
    {
        return $this->source;
    }

    public function target(): Currency
    {
        return $this->target;
    }

    /**
     * Même utilisateur, même source, même cible : la même paire favorite, quel que soit l'identifiant.
     */
    public function isSamePairAs(self $other): bool
    {
        return $this->userId->equals($other->userId)
            && $this->source->equals($other->source)
            && $this->target->equals($other->target);
    }
}
