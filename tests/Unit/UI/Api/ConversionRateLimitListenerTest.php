<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Api;

use App\UI\Api\ConversionRateLimitListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Stockage en mémoire pour le test unitaire seulement : l'application stocke les compteurs dans
 * Redis (tests/Integration/Infrastructure/RateLimiter).
 */
final class ConversionRateLimitListenerTest extends TestCase
{
    private const int LIMIT = 2;

    private InMemoryStorage $storage;
    private TokenStorage $tokenStorage;
    private ConversionRateLimitListener $listener;

    protected function setUp(): void
    {
        $this->storage = new InMemoryStorage();
        $this->tokenStorage = new TokenStorage();
        $this->listener = new ConversionRateLimitListener(
            new RateLimiterFactory(['id' => 'conversions', 'policy' => 'sliding_window', 'limit' => self::LIMIT, 'interval' => '1 minute'], $this->storage),
            $this->tokenStorage,
        );
        $this->authenticate('alice@example.com');
    }

    public function testAcceptedRequestsGetRateLimitHeaders(): void
    {
        $request = $this->conversionRequest();
        $this->listener->onRequest($this->requestEvent($request));

        $response = $this->respond($request);

        self::assertSame('2', $response->headers->get('RateLimit-Limit'));
        self::assertSame('1', $response->headers->get('RateLimit-Remaining'));
        self::assertSame('0', $response->headers->get('RateLimit-Reset'));
    }

    public function testRequestBeyondTheLimitIsRefusedWithRetryAfter(): void
    {
        $this->consume(self::LIMIT);
        $request = $this->conversionRequest();

        try {
            $this->listener->onRequest($this->requestEvent($request));
            self::fail('The request beyond the limit was accepted.');
        } catch (TooManyRequestsHttpException $exception) {
            self::assertSame(429, $exception->getStatusCode());
            self::assertSame(ConversionRateLimitListener::DETAIL, $exception->getMessage());
            $retryAfter = $exception->getHeaders()['Retry-After'] ?? null;
            self::assertIsInt($retryAfter);
            self::assertGreaterThanOrEqual(1, $retryAfter);
            // Échéance arrondie à la seconde supérieure par le limiteur : jusqu'à 61 s pour une fenêtre de 60
            self::assertLessThanOrEqual(61, $retryAfter);
        }

        // La réponse 429 porte aussi les en-têtes RateLimit-*
        $response = $this->respond($request, new Response('', 429));
        self::assertSame('0', $response->headers->get('RateLimit-Remaining'));
        self::assertNotSame('0', $response->headers->get('RateLimit-Reset'));
    }

    public function testEachUserHasItsOwnCounter(): void
    {
        $this->consume(self::LIMIT);
        $this->authenticate('bob@example.com');

        self::assertSame('1', $this->remainingAfter($this->consume(1)));
    }

    public function testKeyIsAHashOfTheUserIdentifier(): void
    {
        $this->consume(1);

        self::assertNotNull($this->storage->fetch('conversions-' . hash('sha256', 'alice@example.com')));
        self::assertNull($this->storage->fetch('conversions-alice@example.com'));
    }

    public function testOtherRoutesAreNotCounted(): void
    {
        $request = Request::create('/api/v1/conversions', 'GET');
        $request->attributes->set('_route', '_api_/conversions{._format}_get_collection');

        for ($i = 0; $i <= self::LIMIT; ++$i) {
            $this->listener->onRequest($this->requestEvent($request));
        }

        self::assertFalse($this->respond($request)->headers->has('RateLimit-Limit'));
        self::assertSame('1', $this->remainingAfter($this->consume(1)));
    }

    public function testSubRequestsAndAnonymousRequestsAreNotCounted(): void
    {
        $this->listener->onRequest($this->requestEvent($this->conversionRequest(), HttpKernelInterface::SUB_REQUEST));
        $this->tokenStorage->setToken(null);
        $this->listener->onRequest($this->requestEvent($this->conversionRequest()));
        $this->authenticate('alice@example.com');

        self::assertSame('1', $this->remainingAfter($this->consume(1)));
    }

    /**
     * Fait passer $count requêtes de conversion, toutes acceptées ; renvoie la dernière.
     */
    private function consume(int $count): Request
    {
        $request = $this->conversionRequest();
        for ($i = 0; $i < $count; ++$i) {
            $request = $this->conversionRequest();
            $this->listener->onRequest($this->requestEvent($request));
        }

        return $request;
    }

    private function remainingAfter(Request $request): ?string
    {
        return $this->respond($request)->headers->get('RateLimit-Remaining');
    }

    private function authenticate(string $email): void
    {
        $this->tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser($email, null, ['ROLE_USER']), 'api', ['ROLE_USER']));
    }

    private function conversionRequest(): Request
    {
        $request = Request::create('/api/v1/conversions', 'POST');
        $request->attributes->set('_route', ConversionRateLimitListener::ROUTE);

        return $request;
    }

    private function requestEvent(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }

    private function respond(Request $request, ?Response $response = null): Response
    {
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response ?? new Response());
        $this->listener->onResponse($event);

        return $event->getResponse();
    }
}
