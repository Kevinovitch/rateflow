<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\QueryBus;
use App\Application\PairHistory\DailyRateView;
use App\Application\PairHistory\GetPairHistory;
use App\Application\PairHistory\InvalidPairHistoryQuery;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Évolution du taux d'une paire (RFL-31, docs/adr/0023-evolution-d-une-paire.md) : envoie
 * GetPairHistory sur le bus de queries et rend un taux par jour de publication de la BCE, en
 * chaînes décimales.
 *
 * Tout paramètre refusé (devise, période) est un 422 au format de ConversionController, une
 * violation par paramètre ; UnsupportedCurrency (422) et ExchangeRateUnavailable (503) sont
 * traduites par exception_to_status (App\UI\Api\ProblemDetailsExceptionListener). Protégée par
 * l'access_control de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
final readonly class PairHistoryController
{
    /** Code de violation (format UUID des codes du Validator) des refus du handler */
    public const string INVALID_PARAMETER_ERROR = '9a7e3c51-0d2b-4f86-b1c4-5e8f2a6d9b30';

    public function __construct(
        private QueryBus $queryBus,
    ) {}

    #[Route('/api/v1/rates/{from}/{to}/history', name: 'api_v1_rate_history', methods: ['GET'], format: 'json')]
    public function __invoke(string $from, string $to, Request $request): JsonResponse
    {
        // Absent ou non scalaire (period[]=1M) : transmis vide, donc refusé
        $period = $request->query->all()[GetPairHistory::PERIOD] ?? '';
        $query = new GetPairHistory($from, $to, \is_string($period) ? $period : '');

        try {
            $history = $this->queryBus->ask($query);
        } catch (InvalidPairHistoryQuery $exception) {
            throw self::violations($query, $exception);
        }

        return new JsonResponse([
            'from' => $history->from,
            'to' => $history->to,
            'period' => $history->period,
            'rates' => array_map(static fn(DailyRateView $rate): array => ['date' => $rate->date, 'rate' => $rate->rate], $history->rates),
        ]);
    }

    private static function violations(GetPairHistory $query, InvalidPairHistoryQuery $exception): UnprocessableEntityHttpException
    {
        $violations = new ConstraintViolationList();
        foreach ($exception->errors() as $parameter => $message) {
            $violations->add(new ConstraintViolation($message, $message, [], $query, $parameter, null, code: self::INVALID_PARAMETER_ERROR));
        }

        return new UnprocessableEntityHttpException(
            $exception->getMessage(),
            new ValidationFailedException($query, $violations),
        );
    }
}
