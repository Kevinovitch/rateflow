<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Api;

use App\UI\Api\AuthenticationProblemDetailsListener;
use App\UI\Api\ProblemDetailsExceptionListener;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshAuthenticationFailureEvent;
use Gesdinet\JWTRefreshTokenBundle\Http\RefreshAuthenticationFailureResponse;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTExpiredEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTNotFoundEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

final class AuthenticationProblemDetailsListenerTest extends TestCase
{
    private AuthenticationProblemDetailsListener $listener;

    protected function setUp(): void
    {
        $this->listener = new AuthenticationProblemDetailsListener();
    }

    public function testLoginFailureHidesExceptionMessage(): void
    {
        $event = new AuthenticationFailureEvent(
            new BadCredentialsException('User "alice@example.com" not found.'),
            new JWTAuthenticationFailureResponse('Bad credentials.'),
        );

        $this->listener->onLoginFailure($event);

        $response = $this->assertProblem($event->getResponse(), AuthenticationProblemDetailsListener::INVALID_CREDENTIALS);
        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
        self::assertStringNotContainsString('alice', (string) $response->getContent());
    }

    public function testTooManyLoginAttemptsIs429WithRetryAfterInSeconds(): void
    {
        $event = new AuthenticationFailureEvent(
            new TooManyLoginAttemptsAuthenticationException(2),
            new JWTAuthenticationFailureResponse('Too many failed login attempts, please try again in 2 minutes.'),
        );

        $this->listener->onLoginFailure($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame(ProblemDetailsExceptionListener::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertSame('120', $response->headers->get('Retry-After'));
        self::assertFalse($response->headers->has('WWW-Authenticate'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Too Many Requests',
            'status' => 429,
            'detail' => AuthenticationProblemDetailsListener::TOO_MANY_LOGIN_ATTEMPTS,
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testTooManyLoginAttemptsWithoutDelayStillGivesARetryAfter(): void
    {
        $event = new AuthenticationFailureEvent(new TooManyLoginAttemptsAuthenticationException(), null);

        $this->listener->onLoginFailure($event);

        self::assertSame('1', $event->getResponse()?->headers->get('Retry-After'));
    }

    public function testMissingInvalidAndExpiredAccessTokens(): void
    {
        $notFound = new JWTNotFoundEvent(new AuthenticationException(), new JWTAuthenticationFailureResponse('JWT Token not found'));
        $invalid = new JWTInvalidEvent(new AuthenticationException(), new JWTAuthenticationFailureResponse('Invalid JWT Token'));
        $expired = new JWTExpiredEvent(new AuthenticationException(), new JWTAuthenticationFailureResponse('Expired JWT Token'));

        $this->listener->onTokenNotFound($notFound);
        $this->listener->onTokenInvalid($invalid);
        $this->listener->onTokenExpired($expired);

        $this->assertProblem($notFound->getResponse(), AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND);
        $this->assertProblem($invalid->getResponse(), AuthenticationProblemDetailsListener::TOKEN_INVALID);
        $this->assertProblem($expired->getResponse(), AuthenticationProblemDetailsListener::TOKEN_EXPIRED);
    }

    public function testRefreshFailureWithoutAuthenticateHeader(): void
    {
        $event = new RefreshAuthenticationFailureEvent(
            new AuthenticationException('Refresh token "abc" is invalid.'),
            new RefreshAuthenticationFailureResponse('Refresh token "abc" is invalid.'),
        );

        $this->listener->onRefreshFailure($event);

        $response = $this->assertProblem($event->getResponse(), AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID);
        self::assertFalse($response->headers->has('WWW-Authenticate'));
        self::assertStringNotContainsString('abc', (string) $response->getContent());
    }

    public function testDefaultsTo401WithoutOriginalResponse(): void
    {
        $event = new JWTNotFoundEvent(new AuthenticationException());

        $this->listener->onTokenNotFound($event);

        $this->assertProblem($event->getResponse(), AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND);
    }

    private function assertProblem(?Response $response, string $detail): Response
    {
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(ProblemDetailsExceptionListener::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Unauthorized',
            'status' => 401,
            'detail' => $detail,
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));

        return $response;
    }
}
