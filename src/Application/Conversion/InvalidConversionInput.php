<?php

declare(strict_types=1);

namespace App\Application\Conversion;

/**
 * Données de conversion refusées : un message et un motif par champ de la commande en erreur
 * (ConvertCurrencyCommand::AMOUNT, SOURCE ou TARGET).
 */
final class InvalidConversionInput extends \RuntimeException
{
    /** @var non-empty-array<string, string> champ => message */
    private readonly array $errors;

    /** @var non-empty-array<string, ConversionInputRefusal> champ => motif */
    private readonly array $refusals;

    /**
     * @param non-empty-array<string, array{ConversionInputRefusal, string}> $refusals champ => [motif, message]
     */
    private function __construct(array $refusals)
    {
        $this->refusals = array_map(static fn(array $refusal): ConversionInputRefusal => $refusal[0], $refusals);
        $this->errors = array_map(static fn(array $refusal): string => $refusal[1], $refusals);

        $lines = [];
        foreach ($this->errors as $field => $message) {
            $lines[] = $field . ': ' . $message;
        }

        parent::__construct(implode("\n", $lines));
    }

    /**
     * @param non-empty-array<string, array{ConversionInputRefusal, string}> $refusals champ => [motif, message]
     */
    public static function withErrors(array $refusals): self
    {
        return new self($refusals);
    }

    /**
     * @return non-empty-array<string, string> champ => message
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return non-empty-array<string, ConversionInputRefusal> champ => motif
     */
    public function refusals(): array
    {
        return $this->refusals;
    }
}
