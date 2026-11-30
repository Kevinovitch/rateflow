<?php

declare(strict_types=1);

namespace App\Domain\Conversion;

use App\Domain\Money\Exception\CurrencyMismatch;
use App\Domain\Money\ExchangeRate;
use App\Domain\Money\Money;
use App\Domain\User\UserId;

/**
 * Conversion effectuée par un utilisateur : montant source, taux appliqué et résultat.
 *
 * Le résultat est toujours calculé ici à partir du taux, jamais fourni de l'extérieur :
 * une conversion ne peut pas être incohérente avec son taux.
 */
final class Conversion
{
    private function __construct(
        private readonly ConversionId $id,
        private readonly UserId $userId,
        private readonly Money $source,
        private readonly Money $result,
        private readonly ExchangeRate $rate,
        private readonly \DateTimeImmutable $occurredAt,
    ) {}

    /**
     * @param \DateTimeImmutable $at moment de la conversion, distinct de la date du taux
     *
     * @throws CurrencyMismatch si le montant n'est pas dans la devise de base du taux
     */
    public static function perform(ConversionId $id, UserId $userId, Money $source, ExchangeRate $rate, \DateTimeImmutable $at): self
    {
        return new self($id, $userId, $source, $rate->convert($source), $rate, $at);
    }

    public function id(): ConversionId
    {
        return $this->id;
    }

    public function userId(): UserId
    {
        return $this->userId;
    }

    public function source(): Money
    {
        return $this->source;
    }

    public function result(): Money
    {
        return $this->result;
    }

    public function rate(): ExchangeRate
    {
        return $this->rate;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
