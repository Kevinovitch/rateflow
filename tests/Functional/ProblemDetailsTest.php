<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProblemDetailsTest extends WebTestCase
{
    public function testUnknownApiRouteReturnsProblemDetails(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/v1/inexistant');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');

        /** @var array<string, mixed> $problem */
        $problem = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('about:blank', $problem['type'] ?? null);
        self::assertSame('Not Found', $problem['title'] ?? null);
        self::assertSame(404, $problem['status'] ?? null);
        self::assertSame('The requested resource was not found.', $problem['detail'] ?? null);
    }
}
