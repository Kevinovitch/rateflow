<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiDocumentationTest extends WebTestCase
{
    public function testSwaggerUiIsServedUnderVersionedPrefix(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/v1/docs', server: ['HTTP_ACCEPT' => 'text/html']);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
    }

    public function testUnversionedPrefixIsNotServed(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api');

        self::assertResponseStatusCodeSame(404);
    }

    public function testOpenApiDocumentExposesMetadataAndBearerSecurityScheme(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/v1/docs.jsonopenapi');

        self::assertResponseStatusCodeSame(200);

        /** @var array{info: array{title: string, version: string}, components: array{securitySchemes: array<string, array<string, string>>}} $document */
        $document = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        self::assertSame('RateFlow API', $document['info']['title']);
        self::assertSame('1.0.0', $document['info']['version']);
        $scheme = $document['components']['securitySchemes']['JWT'] ?? [];
        self::assertSame('http', $scheme['type'] ?? null);
        self::assertSame('bearer', $scheme['scheme'] ?? null);
        self::assertSame('JWT', $scheme['bearerFormat'] ?? null);
    }
}
