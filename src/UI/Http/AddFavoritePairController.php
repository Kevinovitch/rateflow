<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Bus\CommandBus;
use App\Application\Favorite\AddFavoritePairCommand;
use App\Application\Favorite\InvalidFavoritePairInput;
use App\Application\User\UnknownUser;
use App\UI\Http\Request\FavoritePairRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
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
 * Ajout d'une paire de devises aux favoris de l'utilisateur authentifié (RFL-30) : envoie
 * AddFavoritePairCommand sur le bus de commandes.
 *
 * 201 sans en-tête Location : aucune route n'expose une paire seule. Toute donnée refusée est un 422
 * au format de RegisterController, une violation par champ. Une paire déjà en favori est un 409,
 * traduit par exception_to_status (FavoritePairAlreadyAdded, App\UI\Api\ProblemDetailsExceptionListener).
 * Protégée par l'access_control de /api/v1 (config/packages/security.yaml) : 401 sans token.
 */
final readonly class AddFavoritePairController
{
    /** Code de violation (format UUID des codes du Validator) des refus du handler */
    public const string INVALID_FAVORITE_PAIR_ERROR = 'e2a7c4f1-9b3d-4e58-a6c2-7d1f0b9e3a54';

    public function __construct(
        private CommandBus $commandBus,
    ) {}

    #[Route('/api/v1/favorites', name: 'api_v1_favorites_post', methods: ['POST'], format: 'json')]
    public function __invoke(
        #[MapRequestPayload(acceptFormat: 'json')]
        FavoritePairRequest $request,
        #[CurrentUser]
        UserInterface $user,
    ): JsonResponse {
        try {
            $pair = $this->commandBus->dispatch(new AddFavoritePairCommand(
                $user->getUserIdentifier(),
                $request->source,
                $request->target,
            ));
        } catch (InvalidFavoritePairInput $exception) {
            throw $this->violations($request, $exception);
        } catch (UnknownUser) {
            // Utilisateur supprimé entre le chargement par le firewall et l'ajout
            throw new UnauthorizedHttpException('Bearer', 'The authenticated user no longer exists.');
        }

        return new JsonResponse(['source' => $pair->source, 'target' => $pair->target], Response::HTTP_CREATED);
    }

    private function violations(FavoritePairRequest $request, InvalidFavoritePairInput $exception): UnprocessableEntityHttpException
    {
        $violations = new ConstraintViolationList();
        foreach ($exception->errors() as $field => $message) {
            $violations->add(new ConstraintViolation($message, $message, [], $request, $field, null, code: self::INVALID_FAVORITE_PAIR_ERROR));
        }

        return new UnprocessableEntityHttpException(
            $exception->getMessage(),
            new ValidationFailedException($request, $violations),
        );
    }
}
