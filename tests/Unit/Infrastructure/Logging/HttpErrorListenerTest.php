<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Logging;

use App\Domain\Money\Currency;
use App\Domain\Money\Exception\ExchangeRateUnavailable;
use App\Domain\Money\Exception\UnsupportedCurrency;
use App\Infrastructure\Logging\HttpErrorListener;
use App\Tests\Double\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class HttpErrorListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable, string}>
     */
    public static function exceptions(): iterable
    {
        yield '401' => [new UnauthorizedHttpException('Bearer'), LogLevel::INFO];
        yield '404' => [new NotFoundHttpException(), LogLevel::INFO];
        yield '405' => [new MethodNotAllowedHttpException(['GET']), LogLevel::INFO];
        yield '422' => [new UnprocessableEntityHttpException(), LogLevel::INFO];
        yield '429' => [new TooManyRequestsHttpException(60), LogLevel::INFO];
        yield '422 du Domain (exception_to_status)' => [UnsupportedCurrency::forPair(Currency::of('EUR'), Currency::of('IDR')), LogLevel::INFO];
        yield '500 HTTP' => [new HttpException(500), LogLevel::CRITICAL];
        yield '503 HTTP' => [new HttpException(503), LogLevel::CRITICAL];
        yield '503 du Domain (exception_to_status)' => [ExchangeRateUnavailable::forPair(Currency::of('EUR'), Currency::of('USD')), LogLevel::CRITICAL];
        yield 'exception inattendue' => [new \RuntimeException('boom'), LogLevel::CRITICAL];
    }

    #[DataProvider('exceptions')]
    public function testClientErrorsAreInfoAndServerErrorsKeepTheirLevel(\Throwable $exception, string $expectedLevel): void
    {
        $logger = new SpyLogger();
        $listener = new HttpErrorListener(null, $logger, exceptionToStatus: [
            UnsupportedCurrency::class => 422,
            ExchangeRateUnavailable::class => 503,
        ]);

        $listener->logKernelException(new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        ));

        self::assertCount(1, $logger->records);
        self::assertSame($expectedLevel, $logger->records[0]['level']);
        self::assertSame($exception, $logger->records[0]['context']['exception'] ?? null);
    }

    public function testExplicitLevelOfTheFrameworkMappingIsKeptForServerErrors(): void
    {
        $logger = new SpyLogger();
        $listener = new HttpErrorListener(null, $logger, exceptionsMapping: [
            \RuntimeException::class => ['log_level' => LogLevel::WARNING, 'status_code' => null, 'log_channel' => null],
        ]);

        $listener->logKernelException(new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/'),
            HttpKernelInterface::MAIN_REQUEST,
            new \RuntimeException('boom'),
        ));

        self::assertSame(LogLevel::WARNING, $logger->records[0]['level']);
    }
}
