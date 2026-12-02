<?php

declare(strict_types=1);

namespace App\Application\Favorite;

use App\Application\Bus\CommandHandler;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Favorite\Exception\SameCurrencyPair;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Favorite\FavoritePairRepository;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\InvalidCurrency;

/**
 * Ajoute une paire de devises aux favoris de l'utilisateur authentifié (RFL-30).
 *
 * Validation, chaque refus ciblant son champ (InvalidFavoritePairInput) :
 * - source et target : codes ISO 4217 en circulation (Currency) ;
 * - target : distincte de source (règle de FavoritePair), vérifié si les deux codes sont valides.
 *
 * Une paire déjà en favori n'est pas vérifiée ici : le dépôt la refuse (FavoritePairAlreadyAdded),
 * y compris quand deux requêtes simultanées l'ajoutent (contrainte d'unicité de l'adaptateur).
 */
final readonly class AddFavoritePairHandler implements CommandHandler
{
    public function __construct(
        private FavoritePairRepository $favorites,
        private UserIdResolver $userIds,
    ) {}

    /**
     * @throws UnknownUser              si l'utilisateur n'existe plus
     * @throws InvalidFavoritePairInput si un champ est refusé
     * @throws FavoritePairAlreadyAdded si l'utilisateur a déjà cette paire en favori
     */
    public function __invoke(AddFavoritePairCommand $command): FavoritePairView
    {
        $userId = $this->userIds->ofEmail($command->userEmail);

        $errors = [];
        $source = self::currency($command->source, AddFavoritePairCommand::SOURCE, $errors);
        $target = self::currency($command->target, AddFavoritePairCommand::TARGET, $errors);

        $pair = null;
        if (null !== $source && null !== $target) {
            try {
                $pair = FavoritePair::add($this->favorites->nextIdentity(), $userId, $source, $target);
            } catch (SameCurrencyPair) {
                $errors[AddFavoritePairCommand::TARGET] = sprintf('This value should be different from "%s" (%s).', AddFavoritePairCommand::SOURCE, $source->code());
            }
        }

        if ([] !== $errors) {
            throw InvalidFavoritePairInput::withErrors($errors);
        }

        // Sans erreur, la paire a été créée
        \assert(null !== $pair);

        $this->favorites->add($pair);

        return FavoritePairView::of($pair);
    }

    /**
     * @param array<string, string> $errors champ => message
     */
    private static function currency(string $code, string $field, array &$errors): ?Currency
    {
        try {
            return Currency::of($code);
        } catch (InvalidCurrency $exception) {
            $errors[$field] = $exception->getMessage();

            return null;
        }
    }
}
