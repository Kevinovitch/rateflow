<?php

declare(strict_types=1);

namespace App\Tests\Double;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Réponses de tous les clients HTTP du conteneur de test (framework.http_client.mock_response_factory).
 *
 * Le test choisit la prochaine réponse et lit les requêtes reçues, options du client scoped comprises.
 * Sans réponse choisie, la requête échoue : aucun test ne part sur le réseau par accident.
 */
final class HttpResponses
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public array $requests = [];

    private ?MockResponse $next = null;

    public function respondWith(MockResponse $response): void
    {
        $this->next = $response;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        $response = $this->next ?? throw new \LogicException(sprintf('No HTTP response prepared for %s %s.', $method, $url));
        $this->next = null;

        return $response;
    }
}
