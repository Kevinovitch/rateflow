<?php

declare(strict_types=1);

namespace App\UI\Api\Conversion;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use App\Application\Bus\QueryBus;
use App\Application\History\InvalidHistoryQuery;
use App\Application\History\ListConversions;
use App\Application\User\UnknownUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Fournit GET /api/v1/conversions en envoyant ListConversions sur le bus de queries.
 *
 * L'utilisateur est celui du token (Security), jamais un paramètre. Les paramètres sont transmis
 * tels quels ; une valeur qui n'est pas une chaîne (page[]=2) est transmise vide, donc refusée.
 * Les refus du handler deviennent une ValidationException : 422 d'API Platform, une violation par
 * paramètre, comme le paramètre « search » de GET /api/v1/currencies.
 *
 * @implements ProviderInterface<ConversionResource>
 */
final readonly class ConversionCollectionProvider implements ProviderInterface
{
    /** Code de violation (format UUID des codes du Validator) des refus du handler */
    public const string INVALID_PARAMETER_ERROR = '6d3c9a8e-2f41-4b7a-a5c0-91e8d4b2f7c3';

    public function __construct(
        private QueryBus $queryBus,
        private Security $security,
    ) {}

    /**
     * @return TraversablePaginator<ConversionResource>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        // Garanti par l'access_control de /api/v1 : cette opération exige un utilisateur authentifié
        $user = $this->security->getUser() ?? throw new UnauthorizedHttpException('Bearer', 'An access token is required.');
        $query = self::queryParameters($context);

        try {
            $page = $this->queryBus->ask(new ListConversions(
                $user->getUserIdentifier(),
                self::parameter($query, ListConversions::PAGE),
                self::parameter($query, ListConversions::ITEMS_PER_PAGE),
                self::parameter($query, ListConversions::SOURCE),
                self::parameter($query, ListConversions::TARGET),
                self::parameter($query, ListConversions::FROM),
                self::parameter($query, ListConversions::TO),
            ));
        } catch (InvalidHistoryQuery $exception) {
            throw new ValidationException(self::violations($exception));
        } catch (UnknownUser) {
            // Utilisateur supprimé entre le chargement par le firewall et la lecture
            throw new UnauthorizedHttpException('Bearer', 'The authenticated user no longer exists.');
        }

        return new TraversablePaginator(
            new \ArrayIterator(array_map(ConversionResource::fromView(...), $page->conversions)),
            $page->page,
            $page->itemsPerPage,
            $page->totalItems,
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<mixed>
     */
    private static function queryParameters(array $context): array
    {
        $request = $context['request'] ?? null;

        return $request instanceof Request ? $request->query->all() : [];
    }

    /**
     * @param array<mixed> $query
     */
    private static function parameter(array $query, string $name): ?string
    {
        if (!\array_key_exists($name, $query)) {
            return null;
        }

        return \is_string($query[$name]) ? $query[$name] : '';
    }

    private static function violations(InvalidHistoryQuery $exception): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        foreach ($exception->errors() as $parameter => $message) {
            $violations->add(new ConstraintViolation($message, $message, [], null, $parameter, null, code: self::INVALID_PARAMETER_ERROR));
        }

        return $violations;
    }
}
