<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Api;

use App\UI\Api\ProblemDetailsExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class ProblemDetailsExceptionListenerTest extends TestCase
{
    public function testServerErrorDoesNotLeakInternalMessageOutsideDebug(): void
    {
        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: false),
            Request::create('/api/v1/rates'),
            new \RuntimeException('SQLSTATE[08006] password=s3cr3t host=db.internal'),
        );

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(ProblemDetailsExceptionListener::CONTENT_TYPE, $response->headers->get('Content-Type'));

        $content = (string) $response->getContent();
        self::assertStringNotContainsString('s3cr3t', $content);
        self::assertStringNotContainsString('SQLSTATE', $content);
        self::assertStringNotContainsString('trace', $content);
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Internal Server Error',
            'status' => 500,
            'detail' => 'An unexpected error occurred.',
        ], json_decode($content, true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testServerErrorExposesMessageInDebug(): void
    {
        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: true),
            Request::create('/api/v1/rates'),
            new \RuntimeException('Connection refused'),
        );

        self::assertStringContainsString('Connection refused', (string) $event->getResponse()?->getContent());
    }

    public function testHttpExceptionKeepsStatusAndHeaders(): void
    {
        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: false),
            Request::create('/api/v1/rates'),
            new TooManyRequestsHttpException(30, 'Rate limit exceeded.'),
        );

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $response->getStatusCode());
        self::assertSame('30', $response->headers->get('Retry-After'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Too Many Requests',
            'status' => 429,
            'detail' => 'Rate limit exceeded.',
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testNotFoundDoesNotExposeRoutingMessage(): void
    {
        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: true),
            Request::create('/api/v1/inexistant'),
            new NotFoundHttpException('No route found for "GET http://localhost/api/v1/inexistant"'),
        );

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertStringNotContainsString('No route found', (string) $response->getContent());
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Not Found',
            'status' => 404,
            'detail' => 'The requested resource was not found.',
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testValidationFailureListsViolationsByField(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('This value is too short.', null, [], null, 'password', '1234', code: 'too-short'),
            new ConstraintViolation('Global error.', null, [], null, '', null),
        ]);

        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: false),
            Request::create('/api/v1/register', 'POST'),
            new UnprocessableEntityHttpException('raw message', new ValidationFailedException(null, $violations)),
        );

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame(ProblemDetailsExceptionListener::CONTENT_TYPE, $response->headers->get('Content-Type'));
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => "password: This value is too short.\nGlobal error.",
            'violations' => [
                ['propertyPath' => 'password', 'message' => 'This value is too short.', 'code' => 'too-short'],
                ['propertyPath' => '', 'message' => 'Global error.', 'code' => null],
            ],
        ], json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testIgnoresPathsOutsideApiV1(): void
    {
        $event = $this->dispatch(
            new ProblemDetailsExceptionListener(debug: false),
            Request::create('/api/v10/rates'),
            new \RuntimeException('boom'),
        );

        self::assertNull($event->getResponse());
    }

    public function testLeavesApiPlatformOperationsToApiPlatform(): void
    {
        $request = Request::create('/api/v1/rates');
        $request->attributes->set('_api_resource_class', \stdClass::class);

        $event = $this->dispatch(new ProblemDetailsExceptionListener(debug: false), $request, new \RuntimeException('boom'));

        self::assertNull($event->getResponse());
    }

    private function dispatch(ProblemDetailsExceptionListener $listener, Request $request, \Throwable $exception): ExceptionEvent
    {
        $event = new ExceptionEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        $listener($event);

        return $event;
    }
}
