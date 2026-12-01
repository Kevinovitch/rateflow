<?php

declare(strict_types=1);

namespace App\UI\Api\Currency;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Application\Bus\QueryBus;
use App\Application\Currency\ListCurrencies;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fournit GET /api/v1/currencies en envoyant ListCurrencies sur le bus de queries.
 *
 * Le paramètre « search » a déjà été validé par API Platform (CurrencyResource) quand le provider
 * est appelé. Une CurrencyCatalogUnavailable devient une 503 (exception_to_status).
 *
 * @implements ProviderInterface<CurrencyResource>
 */
final readonly class CurrencyCollectionProvider implements ProviderInterface
{
    public function __construct(
        private QueryBus $queryBus,
    ) {}

    /**
     * @return list<CurrencyResource>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array
    {
        $views = $this->queryBus->ask(new ListCurrencies(self::search($context)));

        return array_map(CurrencyResource::fromView(...), $views);
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function search(array $context): ?string
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            return null;
        }

        $search = $request->query->all()['search'] ?? null;

        return \is_string($search) ? $search : null;
    }
}
