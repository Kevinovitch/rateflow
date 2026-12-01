<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Api;

use App\UI\Api\LogoutListener;
use App\UI\Api\ProblemDetailsExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class LogoutListenerTest extends TestCase
{
    public function testFullyAuthenticatedUserMayLogOut(): void
    {
        $event = new LogoutEvent(new Request(), null);

        $this->listener(granted: true)->requireAccessToken($event);

        self::assertNull($event->getResponse());
    }

    public function testLogoutWithoutAccessTokenIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->listener(granted: false)->requireAccessToken(new LogoutEvent(new Request(), null));
    }

    public function testInvalidatedRefreshTokenGives204(): void
    {
        $event = $this->eventWithResponse(new JsonResponse(['code' => 200, 'message' => 'The supplied refresh_token has been invalidated.']));

        $this->listener()->respond($event);

        $this->assertNoContent($event->getResponse());
    }

    public function testUnknownRefreshTokenGivesTheSame204(): void
    {
        $event = $this->eventWithResponse(new JsonResponse(['code' => 200, 'message' => 'The supplied refresh_token is already invalid.']));

        $this->listener()->respond($event);

        $this->assertNoContent($event->getResponse());
    }

    public function testNoResponseYetGives204(): void
    {
        $event = new LogoutEvent(new Request(), null);

        $this->listener()->respond($event);

        $this->assertNoContent($event->getResponse());
    }

    public function testMissingRefreshTokenGives400ProblemDetails(): void
    {
        $event = $this->eventWithResponse(new JsonResponse(['code' => 400, 'message' => 'No refresh_token found.'], Response::HTTP_BAD_REQUEST));

        $this->listener()->respond($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame(ProblemDetailsExceptionListener::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Bad Request',
            'status' => 400,
            'detail' => LogoutListener::REFRESH_TOKEN_MISSING,
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    private function listener(bool $granted = true): LogoutListener
    {
        $checker = self::createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn(mixed $attribute): bool => 'IS_AUTHENTICATED_FULLY' === $attribute && $granted,
        );

        return new LogoutListener($checker);
    }

    private function eventWithResponse(Response $response): LogoutEvent
    {
        $event = new LogoutEvent(new Request(), null);
        $event->setResponse($response);

        return $event;
    }

    private function assertNoContent(?Response $response): void
    {
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }
}
