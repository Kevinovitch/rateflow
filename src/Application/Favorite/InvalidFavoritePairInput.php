<?php

declare(strict_types=1);

namespace App\Application\Favorite;

/**
 * Paire favorite refusée : un message par champ de la commande en erreur
 * (AddFavoritePairCommand::SOURCE ou TARGET).
 */
final class InvalidFavoritePairInput extends \RuntimeException
{
    /**
     * @param non-empty-array<string, string> $errors champ => message
     */
    private function __construct(
        private readonly array $errors,
    ) {
        $lines = [];
        foreach ($errors as $field => $message) {
            $lines[] = $field . ': ' . $message;
        }

        parent::__construct(implode("\n", $lines));
    }

    /**
     * @param non-empty-array<string, string> $errors champ => message
     */
    public static function withErrors(array $errors): self
    {
        return new self($errors);
    }

    /**
     * @return non-empty-array<string, string> champ => message
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
