<?php

declare(strict_types=1);

namespace App\UI\Http;

use App\Application\Health\HealthCheck;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sonde de disponibilité : vérifie les dépendances du service
 * (docs/adr/0004-healthcheck-sonde-de-disponibilite.md).
 *
 * Hors de /api/v1, elle n'est ni versionnée ni décrite dans l'OpenAPI.
 */
final readonly class HealthController
{
    public const string TAG = 'app.health_check';

    private const string OK = 'ok';
    private const string FAIL = 'fail';

    /**
     * @param iterable<HealthCheck> $checks
     */
    public function __construct(
        #[AutowireIterator(self::TAG)]
        private iterable $checks,
    ) {}

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        $results = [];
        foreach ($this->checks as $check) {
            $results[$check->name()] = $check->check() ? self::OK : self::FAIL;
        }
        ksort($results);

        $healthy = !\in_array(self::FAIL, $results, true);

        $response = new JsonResponse(
            [
                'status' => $healthy ? self::OK : self::FAIL,
                'checks' => (object) $results,
            ],
            $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE,
        );
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
