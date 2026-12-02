<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\UI\Api\OpenApiFactory;
use App\UI\Api\ProblemDetailsExceptionListener;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiDocumentationTest extends WebTestCase
{
    private const string PROBLEM_DETAILS_REF = '#/components/schemas/' . OpenApiFactory::PROBLEM_DETAILS_SCHEMA;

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

    /**
     * Routes hors API Platform décrites par App\UI\Api\OpenApiFactory (RFL-43).
     *
     * @return iterable<string, array{string, string, list<string>, list<int>, bool}>
     */
    public static function documentedRoutes(): iterable
    {
        yield 'inscription' => ['/api/v1/register', 'post', ['email', 'password'], [201, 422], false];
        yield 'connexion' => ['/api/v1/login', 'post', ['email', 'password'], [200, 401, 429], false];
        yield 'rafraîchissement' => ['/api/v1/token/refresh', 'post', ['refresh_token'], [200, 401], false];
        yield 'déconnexion' => ['/api/v1/logout', 'post', ['refresh_token'], [204, 400, 401], true];
        yield 'conversion' => ['/api/v1/conversions', 'post', ['amount', 'source', 'target'], [200, 401, 422, 429, 503], true];
        yield 'ajout d\'une paire favorite' => ['/api/v1/favorites', 'post', ['source', 'target'], [201, 401, 409, 422], true];
    }

    /**
     * @param list<string> $requiredFields
     * @param list<int>    $statuses
     */
    #[DataProvider('documentedRoutes')]
    public function testRouteOutsideApiPlatformIsDocumented(string $path, string $method, array $requiredFields, array $statuses, bool $protected): void
    {
        $operation = self::at($this->openApiDocument(), 'paths', $path, $method);
        self::assertIsArray($operation, \sprintf('%s %s absent du document OpenAPI', strtoupper($method), $path));

        self::assertTrue(self::at($operation, 'requestBody', 'required'));
        $json = self::at($operation, 'requestBody', 'content', 'application/json');
        self::assertSame($requiredFields, self::at($json, 'schema', 'required'));
        self::assertSame($requiredFields, self::keys(self::at($json, 'schema', 'properties')));
        self::assertIsArray(self::at($json, 'example'));

        $responses = self::at($operation, 'responses');
        self::assertIsArray($responses);
        self::assertSame($statuses, array_map(intval(...), array_keys($responses)));

        foreach (array_keys($responses) as $status) {
            if ((int) $status < 400) {
                continue;
            }
            self::assertSame(
                ['$ref' => self::PROBLEM_DETAILS_REF],
                self::at($responses, (string) $status, 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'schema'),
                \sprintf('La réponse %s de %s %s doit référencer ProblemDetails', $status, strtoupper($method), $path),
            );
        }

        self::assertSame($protected ? [['JWT' => []]] : [], self::at($operation, 'security'));
    }

    public function testConversionDocumentsAmountAsStringAndRateLimitHeaders(): void
    {
        $operation = self::at($this->openApiDocument(), 'paths', '/api/v1/conversions', 'post');

        self::assertSame('string', self::at($operation, 'requestBody', 'content', 'application/json', 'schema', 'properties', 'amount', 'type'));
        self::assertSame(
            ['amount', 'currency', 'rate', 'rateDate', 'source', 'target'],
            self::at($operation, 'responses', '200', 'content', 'application/json', 'schema', 'required'),
        );
        self::assertSame(
            'This value should be of type string.',
            self::at($operation, 'responses', '422', 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'example', 'violations', '0', 'message'),
        );
        self::assertSame(
            ['Retry-After', 'RateLimit-Limit', 'RateLimit-Remaining', 'RateLimit-Reset'],
            self::keys(self::at($operation, 'responses', '429', 'headers')),
        );
    }

    public function testPairHistoryIsDocumented(): void
    {
        $operation = self::at($this->openApiDocument(), 'paths', '/api/v1/rates/{from}/{to}/history', 'get');
        self::assertIsArray($operation, 'GET /api/v1/rates/{from}/{to}/history absent du document OpenAPI');

        self::assertSame([['JWT' => []]], self::at($operation, 'security'));
        self::assertNull(self::at($operation, 'requestBody'));

        $parameters = self::at($operation, 'parameters');
        self::assertIsArray($parameters);
        self::assertSame(
            [['from', 'path', true], ['to', 'path', true], ['period', 'query', true]],
            array_map(static fn(mixed $parameter): array => [self::at($parameter, 'name'), self::at($parameter, 'in'), self::at($parameter, 'required')], $parameters),
        );
        self::assertSame(['1W', '1M', '3M', '1Y'], self::at($parameters, '2', 'schema', 'enum'));

        $responses = self::at($operation, 'responses');
        self::assertIsArray($responses);
        self::assertSame([200, 401, 422, 503], array_map(intval(...), array_keys($responses)));
        foreach (['401', '422', '503'] as $status) {
            self::assertSame(
                ['$ref' => self::PROBLEM_DETAILS_REF],
                self::at($responses, $status, 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'schema'),
            );
        }

        $ok = self::at($responses, '200', 'content', 'application/json');
        self::assertSame(['from', 'to', 'period', 'rates'], self::at($ok, 'schema', 'required'));
        self::assertSame(['date', 'rate'], self::at($ok, 'schema', 'properties', 'rates', 'items', 'required'));
        // Taux en chaîne décimale, jamais en nombre (ADR 0010)
        self::assertSame('string', self::at($ok, 'schema', 'properties', 'rates', 'items', 'properties', 'rate', 'type'));
        self::assertSame('1.0935', self::at($ok, 'example', 'rates', '0', 'rate'));
        self::assertSame('period', self::at($responses, '422', 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'example', 'violations', '0', 'propertyPath'));
    }

    public function testFavoritesListIsDocumentedAsAProtectedArrayOfPairs(): void
    {
        $operation = self::at($this->openApiDocument(), 'paths', '/api/v1/favorites', 'get');
        self::assertIsArray($operation, 'GET /api/v1/favorites absent du document OpenAPI');

        self::assertNull(self::at($operation, 'requestBody'));
        self::assertSame([200, 401], array_map(intval(...), self::keys(self::at($operation, 'responses'))));
        $json = self::at($operation, 'responses', '200', 'content', 'application/json');
        self::assertSame('array', self::at($json, 'schema', 'type'));
        self::assertSame(['source', 'target'], self::at($json, 'schema', 'items', 'required'));
        self::assertSame(
            ['$ref' => self::PROBLEM_DETAILS_REF],
            self::at($operation, 'responses', '401', 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'schema'),
        );
        self::assertSame([['JWT' => []]], self::at($operation, 'security'));
    }

    public function testFavoriteConflictIsDocumented(): void
    {
        self::assertSame(
            'The pair EUR → USD is already in your favorites.',
            self::at($this->openApiDocument(), 'paths', '/api/v1/favorites', 'post', 'responses', '409', 'content', ProblemDetailsExceptionListener::CONTENT_TYPE, 'example', 'detail'),
        );
    }

    public function testProblemDetailsSchemaDescribesViolations(): void
    {
        $schema = self::at($this->openApiDocument(), 'components', 'schemas', OpenApiFactory::PROBLEM_DETAILS_SCHEMA);

        self::assertSame(['type', 'title', 'status', 'detail'], self::at($schema, 'required'));
        self::assertSame(['type', 'title', 'status', 'detail', 'violations'], self::keys(self::at($schema, 'properties')));
        self::assertSame(['propertyPath', 'message'], self::at($schema, 'properties', 'violations', 'items', 'required'));
    }

    public function testExistingRoutesAreStillDocumented(): void
    {
        $paths = self::at($this->openApiDocument(), 'paths');

        self::assertIsArray(self::at($paths, '/api/v1/currencies', 'get'));
        self::assertIsArray(self::at($paths, '/api/v1/conversions', 'get'));
        self::assertIsArray(self::at($paths, '/api/v1/me', 'get'));
        self::assertIsArray(self::at($paths, '/api/v1/favorites', 'get'));
        // Exactement ces chemins : plus de chemin « api_v1_login » (nom de route) ajouté par Lexik
        $keys = self::keys($paths);
        sort($keys);
        self::assertSame(
            ['/api/v1/conversions', '/api/v1/currencies', '/api/v1/favorites', '/api/v1/login', '/api/v1/logout', '/api/v1/me', '/api/v1/rates/{from}/{to}/history', '/api/v1/register', '/api/v1/token/refresh'],
            $keys,
        );
    }

    private function openApiDocument(): mixed
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/docs.jsonopenapi');
        self::assertResponseStatusCodeSame(200);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * Valeur au bout du chemin de clés, null si une clé manque.
     */
    private static function at(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!\is_array($data) || !\array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return list<int|string>
     */
    private static function keys(mixed $data): array
    {
        return \is_array($data) ? array_keys($data) : [];
    }
}
