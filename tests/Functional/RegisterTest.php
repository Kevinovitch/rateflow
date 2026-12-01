<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\UI\Api\ProblemDetailsExceptionListener;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;

/**
 * POST /api/v1/register : un test par scénario du ticket RFL-8.
 *
 * Chaque test utilise une adresse unique, supprimée à la fin.
 */
final class RegisterTest extends WebTestCase
{
    private const string STRONG_PASSWORD = 'correct-Horse-battery-42';

    private KernelBrowser $client;
    private string $email;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->email = sprintf('register-%s@example.com', bin2hex(random_bytes(6)));
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement('DELETE FROM users WHERE email = ?', [$this->email]);

        parent::tearDown();
    }

    public function testRegistersNewUserWithHashedPassword(): void
    {
        $this->register(strtoupper($this->email), self::STRONG_PASSWORD);

        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $body = $this->json();
        self::assertSame(['id', 'email'], array_keys($body));
        self::assertSame($this->email, $body['email']);
        self::assertIsString($body['id']);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertStringNotContainsString('$2y$', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('$argon', (string) $this->client->getResponse()->getContent());

        $stored = $this->connection()->fetchAssociative('SELECT id, password FROM users WHERE email = ?', [$this->email]);
        self::assertIsArray($stored);
        self::assertSame($body['id'], $stored['id']);
        self::assertIsString($stored['password']);
        self::assertNotSame(self::STRONG_PASSWORD, $stored['password']);
        self::assertStringNotContainsString(self::STRONG_PASSWORD, $stored['password']);
        self::assertTrue((new NativePasswordHasher())->verify($stored['password'], self::STRONG_PASSWORD));
    }

    public function testRejectsAlreadyUsedEmail(): void
    {
        $this->register($this->email, self::STRONG_PASSWORD);
        self::assertResponseStatusCodeSame(201);

        $this->register(strtoupper($this->email), 'another-Strong-password-77');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        $problem = $this->json();
        self::assertSame('about:blank', $problem['type'] ?? null);
        self::assertSame('Unprocessable Content', $problem['title'] ?? null);
        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame('email: This email address is already used.', $problem['detail'] ?? null);
        self::assertSame(['email'], $this->violatedFields($problem));
        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM users WHERE email = ?', [$this->email]));
    }

    public function testRejectsWeakPasswordOnPasswordField(): void
    {
        $this->register($this->email, '1234');

        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Content-Type', ProblemDetailsExceptionListener::CONTENT_TYPE);
        $problem = $this->json();
        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame(['password'], array_values(array_unique($this->violatedFields($problem))));
        self::assertStringNotContainsString('1234', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM users WHERE email = ?', [$this->email]));
    }

    private function register(string $email, string $password): void
    {
        $this->client->request(
            'POST',
            '/api/v1/register',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode(['email' => $email, 'password' => $password], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $problem
     *
     * @return list<string> champ ciblé par chaque violation, dans l'ordre
     */
    private function violatedFields(array $problem): array
    {
        $violations = $problem['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertNotEmpty($violations);

        $fields = [];
        foreach ($violations as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['propertyPath'] ?? null);
            self::assertIsString($violation['message'] ?? null);
            $fields[] = $violation['propertyPath'];
        }

        return $fields;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
