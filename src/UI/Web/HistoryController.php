<?php

declare(strict_types=1);

namespace App\UI\Web;

use App\Application\Bus\QueryBus;
use App\Application\History\ConversionHistoryPage;
use App\Application\History\InvalidHistoryQuery;
use App\Application\History\ListConversions;
use App\Application\User\UnknownUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;

/**
 * Historique des conversions de l'utilisateur connecté (RFL-28), réservé aux utilisateurs connectés
 * (access_control).
 *
 * Envoie sur le bus de queries la même query que GET /api/v1/conversions (ListConversions, RFL-16),
 * à 10 conversions par page : la validation et les bornes de la pagination sont celles du handler.
 * Paramètres GET : page, source, target. Une valeur vide est un paramètre absent (formulaire de
 * filtre laissé vide) ; les devises sont mises en majuscules. Un paramètre refusé (page qui n'est pas
 * un entier positif, valeur qui n'est pas une chaîne) donne la page avec un message et un 400, jamais
 * une 500.
 */
final readonly class HistoryController
{
    public const int ITEMS_PER_PAGE = 10;

    public const string INVALID_PAGE = 'Le numéro de page doit être un entier positif.';
    public const string INVALID_PARAMETERS = 'Les paramètres de la recherche sont invalides.';

    /**
     * @param string $timezone fuseau d'affichage des dates (app.conversion_history.timezone)
     */
    public function __construct(
        private QueryBus $queryBus,
        private Security $security,
        private Environment $twig,
        #[Autowire(param: 'app.conversion_history.timezone')]
        private string $timezone,
    ) {}

    #[Route('/historique', name: 'web_history', methods: ['GET'], locale: 'fr')]
    public function __invoke(Request $request): Response
    {
        // Garanti par l'access_control de /historique
        $user = $this->security->getUser() ?? throw new AccessDeniedException();

        $page = self::parameter($request, ListConversions::PAGE);
        $source = self::currency(self::parameter($request, ListConversions::SOURCE));
        $target = self::currency(self::parameter($request, ListConversions::TARGET));
        // Filtres conservés par les liens de pagination
        $filters = array_filter([ListConversions::SOURCE => $source, ListConversions::TARGET => $target], is_string(...));

        if (false === $page || false === $source || false === $target) {
            return $this->invalid(self::INVALID_PARAMETERS, $filters);
        }

        try {
            $history = $this->queryBus->ask(new ListConversions(
                $user->getUserIdentifier(),
                page: $page,
                itemsPerPage: (string) self::ITEMS_PER_PAGE,
                source: $source,
                target: $target,
            ));
        } catch (InvalidHistoryQuery $exception) {
            return $this->invalid(
                \array_key_exists(ListConversions::PAGE, $exception->errors()) ? self::INVALID_PAGE : self::INVALID_PARAMETERS,
                $filters,
            );
        } catch (UnknownUser) {
            // Utilisateur supprimé entre le chargement par le firewall et la lecture
            throw new AccessDeniedException();
        }

        return $this->render($filters, $history);
    }

    /**
     * @return string|false|null null si absent ou vide, false si ce n'est pas une chaîne (page[]=2)
     */
    private static function parameter(Request $request, string $name): string|false|null
    {
        $value = $request->query->all()[$name] ?? null;
        if (null === $value) {
            return null;
        }
        if (!\is_string($value)) {
            return false;
        }

        $value = trim($value);

        return '' === $value ? null : $value;
    }

    private static function currency(string|false|null $code): string|false|null
    {
        return \is_string($code) ? strtoupper($code) : $code;
    }

    /**
     * @param array<string, string> $filters
     */
    private function invalid(string $error, array $filters): Response
    {
        return $this->render($filters, error: $error, status: Response::HTTP_BAD_REQUEST);
    }

    /**
     * @param array<string, string> $filters
     */
    private function render(array $filters, ?ConversionHistoryPage $history = null, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        $lastPage = null === $history ? 1 : max(1, (int) ceil($history->totalItems / $history->itemsPerPage));

        return new Response($this->twig->render('web/history.html.twig', [
            'history' => $history,
            'filters' => $filters,
            'last_page' => $lastPage,
            'error' => $error,
            'timezone' => $this->timezone,
        ]), $status);
    }
}
