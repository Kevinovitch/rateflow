<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\CommandBus;
use App\Application\User\RegisterUser;
use App\Application\User\RegistrationRefusal;
use App\Application\User\RegistrationRefused;
use App\Domain\User\Email;
use App\UI\Http\Request\RegisterRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Inscription d'un utilisateur.
 *
 * Toute erreur sur les données reçues est un 422 au même format : une violation par champ,
 * rendue en Problem Details par App\UI\Api\ProblemDetailsExceptionListener. Les erreurs
 * de validation sont levées par MapRequestPayload, les refus du Domain (RegistrationRefused) sont
 * traduits ici. RegisterUser passe par le bus de commandes, comme depuis le front (RFL-26,
 * docs/adr/0020-deux-firewalls-session-et-jwt.md).
 */
final readonly class RegisterController
{
    /** Codes de violation (format UUID des codes du Validator) des refus du Domain */
    public const string EMAIL_ALREADY_USED_ERROR = '7c3e2a1d-5f4b-4c8e-9a6d-1b2c3d4e5f60';
    public const string INVALID_EMAIL_ERROR = '3f9a8b7c-6d5e-4f1a-8b2c-9d0e1f2a3b4c';

    public function __construct(
        private CommandBus $commandBus,
    ) {}

    #[Route('/api/v1/register', name: 'api_v1_register', methods: ['POST'], format: 'json')]
    public function __invoke(#[MapRequestPayload(acceptFormat: 'json')] RegisterRequest $request): JsonResponse
    {
        try {
            $id = $this->commandBus->dispatch(new RegisterUser($request->email, $request->password));
        } catch (RegistrationRefused $exception) {
            throw match ($exception->reason) {
                RegistrationRefusal::EmailAlreadyUsed => $this->emailViolation($request, 'This email address is already used.', self::EMAIL_ALREADY_USED_ERROR),
                // Adresse acceptée par la contrainte Email mais refusée par le Domain
                RegistrationRefusal::InvalidEmail => $this->emailViolation($request, 'This value is not a valid email address.', self::INVALID_EMAIL_ERROR),
            };
        }

        // Jamais l'empreinte du mot de passe : seulement l'identifiant et l'adresse normalisée
        return new JsonResponse(
            [
                'id' => $id->toString(),
                'email' => Email::fromString($request->email)->toString(),
            ],
            // Sans en-tête Location : aucune route GET /api/v1/users/{id} ne l'exposerait encore
            Response::HTTP_CREATED,
        );
    }

    private function emailViolation(RegisterRequest $request, string $message, string $code): UnprocessableEntityHttpException
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation($message, $message, [], $request, 'email', $request->email, code: $code),
        ]);

        return new UnprocessableEntityHttpException(
            $message,
            new ValidationFailedException($request, $violations),
        );
    }
}
