<?php

declare(strict_types=1);

namespace App\Tests\Unit\UI\Http;

use App\Application\Health\HealthCheck;
use App\UI\Http\HealthController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class HealthControllerTest extends TestCase
{
    public function testAllChecksPassingReturnsOk(): void
    {
        $response = (new HealthController([self::check('database', true), self::check('redis', true)]))();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']],
            self::decode($response),
        );
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testOneFailingCheckReturnsServiceUnavailable(): void
    {
        $response = (new HealthController([self::check('database', true), self::check('redis', false)]))();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(
            ['status' => 'fail', 'checks' => ['database' => 'ok', 'redis' => 'fail']],
            self::decode($response),
        );
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testAllChecksFailingReturnsServiceUnavailable(): void
    {
        $response = (new HealthController([self::check('database', false), self::check('redis', false)]))();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
        self::assertSame(
            ['status' => 'fail', 'checks' => ['database' => 'fail', 'redis' => 'fail']],
            self::decode($response),
        );
    }

    public function testChecksAreListedInStableOrder(): void
    {
        $response = (new HealthController([self::check('redis', true), self::check('database', true)]))();

        self::assertSame('{"status":"ok","checks":{"database":"ok","redis":"ok"}}', $response->getContent());
    }

    private static function check(string $name, bool $healthy): HealthCheck
    {
        return new readonly class ($name, $healthy) implements HealthCheck {
            public function __construct(
                private string $name,
                private bool $healthy,
            ) {}

            public function name(): string
            {
                return $this->name;
            }

            public function check(): bool
            {
                return $this->healthy;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(JsonResponse $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
