<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthTest extends WebTestCase
{
    public function testHealthReportsEveryDependencyAsOk(): void
    {
        $client = self::createClient();

        $client->request('GET', '/health');

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(
            ['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']],
            json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testHealthIsNeitherVersionedNorDocumented(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/v1/health');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/api/v1/docs.jsonopenapi');
        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('/health', (string) $client->getResponse()->getContent());
    }
}
