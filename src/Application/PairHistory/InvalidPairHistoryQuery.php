<?php

declare(strict_types=1);

namespace App\Application\PairHistory;

/**
 * Paramètres de l'évolution d'une paire refusés : un message par paramètre en erreur
 * (GetPairHistory::FROM, TO ou PERIOD).
 */
final class InvalidPairHistoryQuery extends \RuntimeException
{
    /**
     * @param non-empty-array<string, string> $errors paramètre => message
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
     * @param non-empty-array<string, string> $errors paramètre => message
     */
    public static function withErrors(array $errors): self
    {
        return new self($errors);
    }

    /**
     * @return non-empty-array<string, string> paramètre => message
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
