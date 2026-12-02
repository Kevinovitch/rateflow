<?php

declare(strict_types=1);

namespace App\Application\History;

/**
 * Paramètres de lecture de l'historique refusés : un message par paramètre en erreur
 * (ListConversions::PAGE, ITEMS_PER_PAGE, FROM ou TO).
 */
final class InvalidHistoryQuery extends \RuntimeException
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
