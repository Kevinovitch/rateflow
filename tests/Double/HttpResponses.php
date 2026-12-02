<?php

declare(strict_types=1);

namespace App\Tests\Double;

use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Réponses du client frankfurter.client dans le conteneur de test (app.test.frankfurter_transport, config/services.yaml).
 *
 * Le test choisit les prochaines réponses, servies dans l'ordre, et lit les requêtes reçues, options du
 * client scoped comprises. Sans réponse choisie, la requête échoue : aucun test ne part sur le réseau par accident.
 */
final class HttpResponses
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<MockResponse> */
    private array $next = [];

    /**
     * Remplace les réponses en attente : une par requête à venir, dans l'ordre.
     */
    public function respondWith(MockResponse ...$responses): void
    {
        $this->next = array_values($responses);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        return array_shift($this->next) ?? throw new \LogicException(sprintf('No HTTP response prepared for %s %s.', $method, $url));
    }
}
