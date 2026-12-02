<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\CommandBus;
use App\Application\Conversion\ConvertCurrencyCommand;
use App\Application\Conversion\InvalidConversionInput;
use App\Application\User\UnknownUser;
use App\UI\Http\Request\ConversionRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Conversion d'un montant (RFL-14) : envoie ConvertCurrencyCommand sur le bus de commandes et rend
 * son résultat, montants et taux en chaînes.
 *
 * 200 sans en-tête Location : la conversion n'est pas encore enregistrée (RFL-15), aucune route
 * ne l'exposerait. Toute donnée refusée est un 422 au format de RegisterController, une violation
 * par champ ; UnsupportedCurrency (422) et ExchangeRateUnavailable ou CurrencyCatalogUnavailable
 * (503) sont traduites par exception_to_status (App\UI\Api\ProblemDetailsExceptionListener).
 * Protégée par l'access_control de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
final readonly class ConversionController
{
    /** Code de violation (format UUID des codes du Validator) des refus du handler */
    public const string INVALID_CONVERSION_ERROR = 'b4f1c2d3-8e7a-4c6b-9d5e-2a1f0e9d8c7b';

    public function __construct(
        private CommandBus $commandBus,
    ) {}

    #[Route('/api/v1/conversions', name: 'api_v1_conversions', methods: ['POST'], format: 'json')]
    public function __invoke(
        #[MapRequestPayload(acceptFormat: 'json')]
        ConversionRequest $request,
        #[CurrentUser]
        UserInterface $user,
    ): JsonResponse {
        try {
            $result = $this->commandBus->dispatch(new ConvertCurrencyCommand(
                $user->getUserIdentifier(),
                $request->amount,
                $request->source,
                $request->target,
            ));
        } catch (InvalidConversionInput $exception) {
            throw $this->violations($request, $exception);
        } catch (UnknownUser) {
            // Utilisateur supprimé entre le chargement par le firewall et la conversion
            throw new UnauthorizedHttpException('Bearer', 'The authenticated user no longer exists.');
        }

        return new JsonResponse([
            'amount' => $result->amount,
            'currency' => $result->currency,
            'rate' => $result->rate,
            'rateDate' => $result->rateDate,
            'source' => $result->source,
            'target' => $result->target,
        ]);
    }

    private function violations(ConversionRequest $request, InvalidConversionInput $exception): UnprocessableEntityHttpException
    {
        $violations = new ConstraintViolationList();
        foreach ($exception->errors() as $field => $message) {
            $violations->add(new ConstraintViolation($message, $message, [], $request, $field, null, code: self::INVALID_CONVERSION_ERROR));
        }

        return new UnprocessableEntityHttpException(
            $exception->getMessage(),
            new ValidationFailedException($request, $violations),
        );
    }
}
