<?php

declare(strict_types=1);

namespace App\UI\Api;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Components;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use ApiPlatform\OpenApi\OpenApi;
use App\Domain\Money\Period;
use App\UI\Http\AddFavoritePairController;
use App\UI\Http\PairHistoryController;
use App\UI\Http\RegisterController;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Documentation OpenAPI des routes de /api/v1 qui ne sont pas des opérations API Platform (RFL-43) :
 * inscription, connexion, rafraîchissement du token, déconnexion (firewall api), POST
 * /api/v1/conversions, GET /api/v1/me, GET /api/v1/rates/{from}/{to}/history (RFL-31), POST et
 * GET /api/v1/favorites (RFL-30) (contrôleurs de App\UI\Http).
 *
 * Ne fait que décrire : aucun contrôleur ni écouteur n'en dépend. Les statuts et corps sont ceux
 * des contrôleurs, de App\UI\Api\AuthenticationProblemDetailsListener, LogoutListener,
 * ConversionRateLimitListener et ProblemDetailsExceptionListener ; les détails des exemples
 * reprennent leurs constantes. Toute réponse d'erreur référence le schéma ProblemDetails.
 *
 * La documentation de la connexion par Lexik est désactivée (config/packages/lexik_jwt_authentication.yaml) :
 * elle prenait le nom de la route (api_v1_login) pour un chemin et ne décrivait que la réponse 200.
 */
#[AsDecorator(decorates: 'api_platform.openapi.factory')]
final readonly class OpenApiFactory implements OpenApiFactoryInterface
{
    public const string PROBLEM_DETAILS_SCHEMA = 'ProblemDetails';

    private const string PROBLEM_DETAILS_REF = '#/components/schemas/' . self::PROBLEM_DETAILS_SCHEMA;
    private const string JSON = 'application/json';

    // Exemples
    private const string EMAIL = 'alice@example.com';
    private const string USER_ID = '0193a6f2-4c1e-7b8a-9d2f-3e5b6c7d8e9f';
    private const string ACCESS_TOKEN = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9.eyJpYXQiOjE3OTY2NDQ4MDAsImV4cCI6MTc5NjY0NTcwMCwicm9sZXMiOlsiUk9MRV9VU0VSIl0sInVzZXJuYW1lIjoiYWxpY2VAZXhhbXBsZS5jb20ifQ.c2lnbmF0dXJl';
    private const string REFRESH_TOKEN = '3f8d2c1b7a6e5d4c3b2a19f8e7d6c5b4a3928f7e6d5c4b3a291807f6e5d4c3b2a1908f7e6d5c4b3a2918f7e6d5c4b3a29180f7e6d5c4b3a2918f7e6d5c4b3a291';

    public function __construct(
        #[AutowireDecorated]
        private OpenApiFactoryInterface $decorated,
    ) {}

    /**
     * @param array<string, mixed> $context
     */
    public function __invoke(array $context = []): OpenApi
    {
        $openApi = ($this->decorated)($context);

        $openApi = $openApi->withComponents($this->withProblemDetailsSchema($openApi->getComponents()));

        $paths = $openApi->getPaths();
        $paths->addPath('/api/v1/register', (new PathItem())->withPost($this->register()));
        $paths->addPath('/api/v1/login', (new PathItem())->withPost($this->login()));
        $paths->addPath('/api/v1/token/refresh', (new PathItem())->withPost($this->refresh()));
        $paths->addPath('/api/v1/logout', (new PathItem())->withPost($this->logout()));
        $paths->addPath('/api/v1/me', (new PathItem())->withGet($this->me()));
        $paths->addPath('/api/v1/rates/{from}/{to}/history', (new PathItem())->withGet($this->pairHistory()));
        // Même chemin que GET /api/v1/conversions (API Platform) : on complète son PathItem
        $conversions = $paths->getPath('/api/v1/conversions') ?? new PathItem();
        $paths->addPath('/api/v1/conversions', $conversions->withPost($this->convert()));
        $paths->addPath('/api/v1/favorites', (new PathItem())->withPost($this->addFavorite())->withGet($this->listFavorites()));

        return $openApi;
    }

    private function withProblemDetailsSchema(Components $components): Components
    {
        $schemas = $components->getSchemas() ?? new \ArrayObject();
        $schemas[self::PROBLEM_DETAILS_SCHEMA] = new \ArrayObject([
            'type' => 'object',
            'description' => 'Error in the Problem Details format (RFC 9457, formerly RFC 7807), served as application/problem+json.',
            'required' => ['type', 'title', 'status', 'detail'],
            'properties' => [
                'type' => ['type' => 'string', 'example' => 'about:blank'],
                'title' => ['type' => 'string', 'description' => 'HTTP reason phrase of the status.', 'example' => 'Unprocessable Content'],
                'status' => ['type' => 'integer', 'example' => 422],
                'detail' => ['type' => 'string', 'description' => 'Explanation of this occurrence; for a validation error, one "field: message" line per violation.'],
                'violations' => [
                    'type' => 'array',
                    'description' => 'Validation errors only (422): one entry per refused field.',
                    'items' => [
                        'type' => 'object',
                        'required' => ['propertyPath', 'message'],
                        'properties' => [
                            'propertyPath' => ['type' => 'string', 'example' => 'amount'],
                            'message' => ['type' => 'string', 'example' => 'This value should be strictly positive.'],
                            'code' => ['type' => ['string', 'null'], 'description' => 'Constraint violation code (UUID).'],
                        ],
                    ],
                ],
            ],
        ]);

        return $components->withSchemas($schemas);
    }

    private function register(): Operation
    {
        return new Operation(
            operationId: 'api_v1_register',
            tags: ['Authentication'],
            responses: [
                201 => $this->json('User registered. No Location header.', [
                    'type' => 'object',
                    'required' => ['id', 'email'],
                    'properties' => [
                        'id' => ['type' => 'string', 'format' => 'uuid'],
                        'email' => ['type' => 'string', 'format' => 'email', 'description' => 'Normalized (trimmed, lowercased) address.'],
                    ],
                ], ['id' => self::USER_ID, 'email' => self::EMAIL]),
                422 => $this->problem('Invalid data: one violation per refused field (blank, invalid or already used email, weak password...).', 422, 'email: This email address is already used.', [
                    ['propertyPath' => 'email', 'message' => 'This email address is already used.', 'code' => RegisterController::EMAIL_ALREADY_USED_ERROR],
                ]),
            ],
            summary: 'Registers a user.',
            description: 'Creates an account. The password must be 8 to 4096 characters long and strong enough (Symfony PasswordStrength constraint).',
            requestBody: $this->requestBody([
                'type' => 'object',
                'required' => ['email', 'password'],
                'properties' => [
                    'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 180],
                    'password' => ['type' => 'string', 'format' => 'password', 'minLength' => 8, 'maxLength' => 4096],
                ],
            ], ['email' => self::EMAIL, 'password' => 'correct-Horse-battery-42']),
            security: [],
        );
    }

    private function login(): Operation
    {
        return new Operation(
            operationId: 'api_v1_login',
            tags: ['Authentication'],
            responses: [
                200 => $this->tokens('Authenticated: a 15-minute access token and a single-use refresh token, valid 30 days.'),
                401 => $this->problem('Invalid credentials: same response whether the address exists or not.', 401, AuthenticationProblemDetailsListener::INVALID_CREDENTIALS),
                429 => $this->problem(
                    'Too many failed login attempts for this address and IP, or for this IP.',
                    429,
                    AuthenticationProblemDetailsListener::TOO_MANY_LOGIN_ATTEMPTS,
                    headers: ['Retry-After' => $this->header('Seconds to wait before a new attempt.', 60)],
                ),
            ],
            summary: 'Logs in and returns a token pair.',
            requestBody: $this->requestBody([
                'type' => 'object',
                'required' => ['email', 'password'],
                'properties' => [
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'password' => ['type' => 'string', 'format' => 'password'],
                ],
            ], ['email' => self::EMAIL, 'password' => 'correct-Horse-battery-42']),
            security: [],
        );
    }

    private function refresh(): Operation
    {
        return new Operation(
            operationId: 'api_v1_token_refresh',
            tags: ['Authentication'],
            responses: [
                200 => $this->tokens('New token pair. The refresh token sent is invalidated (rotation).'),
                401 => $this->problem('Refresh token missing, unknown, already used or expired.', 401, AuthenticationProblemDetailsListener::REFRESH_TOKEN_INVALID),
            ],
            summary: 'Exchanges a refresh token for a new token pair.',
            requestBody: $this->refreshTokenBody(),
            security: [],
        );
    }

    private function logout(): Operation
    {
        return new Operation(
            operationId: 'api_v1_logout',
            tags: ['Authentication'],
            responses: [
                204 => new Response('Refresh token invalidated. Same response if it was unknown, already invalidated or belongs to another user.'),
                400 => $this->problem('No refresh_token in the body.', 400, LogoutListener::REFRESH_TOKEN_MISSING),
                401 => $this->unauthorized(),
            ],
            summary: 'Logs out by invalidating a refresh token.',
            description: 'Requires a valid access token. The access token itself stays valid until it expires (stateless JWT).',
            requestBody: $this->refreshTokenBody(),
            security: [['JWT' => []]],
        );
    }

    private function me(): Operation
    {
        return new Operation(
            operationId: 'api_v1_me',
            tags: ['User'],
            responses: [
                200 => $this->json('The authenticated user. Never cached (Cache-Control: no-store, private).', [
                    'type' => 'object',
                    'required' => ['id', 'email'],
                    'properties' => [
                        'id' => ['type' => 'string', 'format' => 'uuid'],
                        'email' => ['type' => 'string', 'format' => 'email'],
                    ],
                ], ['id' => self::USER_ID, 'email' => self::EMAIL]),
                401 => $this->unauthorized(),
            ],
            summary: 'Returns the authenticated user.',
            security: [['JWT' => []]],
        );
    }

    private function pairHistory(): Operation
    {
        $periods = Period::values();

        return new Operation(
            operationId: 'api_v1_rate_history',
            tags: ['Rates'],
            responses: [
                200 => $this->json('ECB reference rates of the pair, oldest first: one per ECB publication day of the period. Days without publication (weekends, holidays) are absent. Rates are decimal strings.', [
                    'type' => 'object',
                    'required' => ['from', 'to', 'period', 'rates'],
                    'properties' => [
                        'from' => ['type' => 'string', 'description' => 'Base currency (ISO 4217).'],
                        'to' => ['type' => 'string', 'description' => 'Quote currency (ISO 4217).'],
                        'period' => ['type' => 'string', 'enum' => $periods],
                        'rates' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'required' => ['date', 'rate'],
                                'properties' => [
                                    'date' => ['type' => 'string', 'format' => 'date', 'description' => 'Publication date of the rate.'],
                                    'rate' => ['type' => 'string', 'description' => 'ECB reference rate from the base to the quote currency, exactly as published.'],
                                ],
                            ],
                        ],
                    ],
                ], [
                    'from' => 'EUR',
                    'to' => 'USD',
                    'period' => '1W',
                    'rates' => [
                        ['date' => '2026-11-25', 'rate' => '1.0935'],
                        ['date' => '2026-11-26', 'rate' => '1.0975'],
                        ['date' => '2026-11-27', 'rate' => '1.0957'],
                        ['date' => '2026-11-30', 'rate' => '1.0894'],
                        ['date' => '2026-12-01', 'rate' => '1.0907'],
                        ['date' => '2026-12-02', 'rate' => '1.0856'],
                    ],
                ]),
                401 => $this->unauthorized(),
                422 => $this->problem(
                    'Invalid parameter: one violation per refused parameter (from, to: current ISO 4217 codes, different from each other; period: one of ' . implode(', ', $periods) . '). Also returned without violations when the ECB does not quote the pair.',
                    422,
                    'period: "5Y" is not a supported period (expected one of ' . implode(', ', $periods) . ').',
                    [['propertyPath' => 'period', 'message' => '"5Y" is not a supported period (expected one of ' . implode(', ', $periods) . ').', 'code' => PairHistoryController::INVALID_PARAMETER_ERROR]],
                ),
                503 => $this->problem('No rate series available: the rate source is unreachable and no series is cached.', 503, 'An unexpected error occurred.'),
            ],
            summary: 'Returns the evolution of a currency pair.',
            description: 'ECB reference rates of the pair over a period ending today (Frankfurt time). A series is cached for one hour.',
            parameters: [
                new Parameter('from', 'path', 'Base currency, ISO 4217 code in uppercase.', true, schema: ['type' => 'string'], example: 'EUR'),
                new Parameter('to', 'path', 'Quote currency, ISO 4217 code in uppercase.', true, schema: ['type' => 'string'], example: 'USD'),
                new Parameter('period', 'query', 'Length of the period, ending today: one week, one month, three months or one year.', true, schema: ['type' => 'string', 'enum' => $periods], example: '1M'),
            ],
            security: [['JWT' => []]],
        );
    }

    private function convert(): Operation
    {
        $rateLimit = $this->rateLimitHeaders();

        return new Operation(
            operationId: 'api_v1_conversions_post',
            tags: ['Conversion'],
            responses: [
                200 => $this->json('Converted amount. Amounts and rate are decimal strings.', [
                    'type' => 'object',
                    'required' => ['amount', 'currency', 'rate', 'rateDate', 'source', 'target'],
                    'properties' => [
                        'amount' => ['type' => 'string', 'description' => 'Converted amount, at the precision of the target currency.'],
                        'currency' => ['type' => 'string', 'description' => 'Currency of the converted amount (the target).'],
                        'rate' => ['type' => 'string', 'description' => 'ECB reference rate from source to target.'],
                        'rateDate' => ['type' => 'string', 'format' => 'date', 'description' => 'Publication date of the rate.'],
                        'source' => ['type' => 'string'],
                        'target' => ['type' => 'string'],
                    ],
                ], ['amount' => '108.50', 'currency' => 'USD', 'rate' => '1.085', 'rateDate' => '2026-12-01', 'source' => 'EUR', 'target' => 'USD'], $rateLimit),
                401 => $this->unauthorized(),
                422 => $this->problem(
                    'Invalid data: one violation per refused field. amount must be a JSON string (a JSON number is refused), strictly positive, with at most the decimals of the source currency, up to 1000000000; source and target must be offered currencies.',
                    422,
                    'amount: This value should be of type string.',
                    [['propertyPath' => 'amount', 'message' => 'This value should be of type string.', 'code' => null]],
                    $rateLimit,
                ),
                429 => $this->problem(
                    'Too many conversions for this user in the sliding window.',
                    429,
                    ConversionRateLimitListener::DETAIL,
                    headers: ['Retry-After' => $this->header('Seconds to wait before a new request.', 12)] + $this->rateLimitHeaders(0, 12),
                ),
                503 => $this->problem(
                    'No exchange rate available (neither fresh nor last known) or currency list unavailable.',
                    503,
                    'An unexpected error occurred.',
                    headers: $rateLimit,
                ),
            ],
            summary: 'Converts an amount.',
            description: 'Converts an amount with the ECB reference rate and records it in the history of the authenticated user. Rate limited per user.',
            requestBody: $this->requestBody([
                'type' => 'object',
                'required' => ['amount', 'source', 'target'],
                'properties' => [
                    'amount' => ['type' => 'string', 'description' => 'Decimal string, never a JSON number.', 'example' => '100'],
                    'source' => ['type' => 'string', 'description' => 'ISO 4217 code.', 'example' => 'EUR'],
                    'target' => ['type' => 'string', 'description' => 'ISO 4217 code.', 'example' => 'USD'],
                ],
            ], ['amount' => '100', 'source' => 'EUR', 'target' => 'USD']),
            security: [['JWT' => []]],
        );
    }

    private function addFavorite(): Operation
    {
        $pair = $this->favoritePairSchema();

        return new Operation(
            operationId: 'api_v1_favorites_post',
            tags: ['Favorites'],
            responses: [
                201 => $this->json('Pair added to the favorites of the authenticated user. No Location header.', $pair, ['source' => 'EUR', 'target' => 'USD']),
                401 => $this->unauthorized(),
                409 => $this->problem('The authenticated user already has this pair in their favorites.', 409, 'The pair EUR → USD is already in your favorites.'),
                422 => $this->problem(
                    'Invalid data: one violation per refused field. source and target must be current ISO 4217 codes, in uppercase, and differ.',
                    422,
                    'target: This value should be different from "source" (EUR).',
                    [['propertyPath' => 'target', 'message' => 'This value should be different from "source" (EUR).', 'code' => AddFavoritePairController::INVALID_FAVORITE_PAIR_ERROR]],
                ),
            ],
            summary: 'Adds a currency pair to the favorites.',
            description: 'The direction matters: EUR → USD and USD → EUR are two pairs. A pair is added only once per user.',
            requestBody: $this->requestBody($pair, ['source' => 'EUR', 'target' => 'USD']),
            security: [['JWT' => []]],
        );
    }

    private function listFavorites(): Operation
    {
        return new Operation(
            operationId: 'api_v1_favorites_get',
            tags: ['Favorites'],
            responses: [
                200 => $this->json(
                    'Favorite pairs of the authenticated user only, sorted by source then target code; empty if none. Never cached (Cache-Control: no-store, private).',
                    ['type' => 'array', 'items' => $this->favoritePairSchema()],
                    [['source' => 'EUR', 'target' => 'USD'], ['source' => 'USD', 'target' => 'JPY']],
                ),
                401 => $this->unauthorized(),
            ],
            summary: 'Lists the favorite currency pairs.',
            security: [['JWT' => []]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function favoritePairSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['source', 'target'],
            'properties' => [
                'source' => ['type' => 'string', 'description' => 'ISO 4217 code.', 'example' => 'EUR'],
                'target' => ['type' => 'string', 'description' => 'ISO 4217 code, different from source.', 'example' => 'USD'],
            ],
        ];
    }

    private function tokens(string $description): Response
    {
        return $this->json($description, [
            'type' => 'object',
            'required' => ['token', 'refresh_token'],
            'properties' => [
                'token' => ['type' => 'string', 'description' => 'JWT access token (RS256), sent as "Authorization: Bearer <token>".'],
                'refresh_token' => ['type' => 'string', 'description' => 'Opaque single-use refresh token.'],
            ],
        ], ['token' => self::ACCESS_TOKEN, 'refresh_token' => self::REFRESH_TOKEN]);
    }

    private function refreshTokenBody(): RequestBody
    {
        return $this->requestBody([
            'type' => 'object',
            'required' => ['refresh_token'],
            'properties' => ['refresh_token' => ['type' => 'string']],
        ], ['refresh_token' => self::REFRESH_TOKEN]);
    }

    private function unauthorized(): Response
    {
        return $this->problem(
            'Access token missing, invalid or expired. Comes with "WWW-Authenticate: Bearer".',
            401,
            AuthenticationProblemDetailsListener::TOKEN_NOT_FOUND,
            headers: ['WWW-Authenticate' => $this->header('Authentication scheme.', 'Bearer')],
        );
    }

    /**
     * @return array<string, \ArrayObject<string, mixed>>
     */
    private function rateLimitHeaders(int $remaining = 59, int $reset = 0): array
    {
        return [
            'RateLimit-Limit' => $this->header('Requests allowed per window.', 60),
            'RateLimit-Remaining' => $this->header('Requests left in the window.', $remaining),
            'RateLimit-Reset' => $this->header('Seconds before a request is accepted again, 0 if some are left.', $reset),
        ];
    }

    /**
     * @return \ArrayObject<string, mixed>
     */
    private function header(string $description, int|string $example): \ArrayObject
    {
        /** @var \ArrayObject<string, mixed> $header */
        $header = new \ArrayObject([
            'description' => $description,
            'schema' => ['type' => \is_int($example) ? 'integer' : 'string'],
            'example' => $example,
        ]);

        return $header;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $example
     */
    private function requestBody(array $schema, array $example): RequestBody
    {
        return new RequestBody(
            content: new \ArrayObject([self::JSON => new MediaType(new \ArrayObject($schema), $example)]),
            required: true,
        );
    }

    /**
     * @param array<string, mixed>                       $schema
     * @param array<array-key, mixed>                    $example
     * @param array<string, \ArrayObject<string, mixed>> $headers
     */
    private function json(string $description, array $schema, array $example, array $headers = []): Response
    {
        return new Response(
            $description,
            new \ArrayObject([self::JSON => new MediaType(new \ArrayObject($schema), $example)]),
            [] !== $headers ? new \ArrayObject($headers) : null,
        );
    }

    /**
     * @param list<array{propertyPath: string, message: string, code: string|null}>|null $violations
     * @param array<string, \ArrayObject<string, mixed>>                                 $headers
     */
    private function problem(string $description, int $status, string $detail, ?array $violations = null, array $headers = []): Response
    {
        $example = [
            'type' => 'about:blank',
            'title' => HttpResponse::$statusTexts[$status] ?? 'Unknown Error',
            'status' => $status,
            'detail' => $detail,
        ];
        if (null !== $violations) {
            $example['violations'] = $violations;
        }

        return new Response(
            $description,
            new \ArrayObject([
                ProblemDetailsExceptionListener::CONTENT_TYPE => new MediaType(new \ArrayObject(['$ref' => self::PROBLEM_DETAILS_REF]), $example),
            ]),
            [] !== $headers ? new \ArrayObject($headers) : null,
        );
    }
}
