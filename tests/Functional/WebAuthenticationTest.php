<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Inscription, connexion et déconnexion du front (RFL-26) : firewall main en session avec CSRF,
 * à côté du firewall api en JWT (docs/adr/0020-deux-firewalls-session-et-jwt.md).
 */
final class WebAuthenticationTest extends WebTestCase
{
    private const string EMAIL = 'web-auth@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // La page de conversion (RFL-27) demande la liste des devises à Frankfurter, simulé : un seul
        // kernel pour que la réponse préparée reste celle du client, servie une fois puis mise en cache
        $this->client->disableReboot();
        $this->exchangeRatesCache()->clear();
        $currencies = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/currencies.json');
        self::assertIsString($currencies);
        KernelServices::get(HttpResponses::class)->respondWith(new MockResponse($currencies));
    }

    protected function tearDown(): void
    {
        $this->exchangeRatesCache()->clear();
        $this->deleteUser();

        parent::tearDown();
    }

    public function testRegistrationLogsInAndRedirectsToConversion(): void
    {
        $this->register(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/conversion');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Conversion');
        self::assertSelectorTextSame('.flash-success p', 'Compte créé');
        self::assertSelectorTextContains('nav ul[data-menu="authenticated"]', 'Connecté : ' . self::EMAIL);
        self::assertSame(1, $this->countUsers());
    }

    public function testRegisteredUserCanLogInThroughTheApi(): void
    {
        $this->register(self::EMAIL, self::PASSWORD);
        self::assertResponseRedirects('/conversion');

        // Même cas d'usage que POST /api/v1/register : le compte sert aussi à l'API (JWT)
        $this->client->jsonRequest('POST', '/api/v1/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        self::assertJson((string) $this->client->getResponse()->getContent());
    }

    public function testRegistrationWithAlreadyUsedEmailIsRefused(): void
    {
        $this->client->jsonRequest('POST', '/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);

        $this->register(strtoupper(self::EMAIL), self::PASSWORD);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Cette adresse e-mail est déjà utilisée.');
        self::assertSelectorExists('nav ul[data-menu="anonymous"]');
        self::assertSame(1, $this->countUsers());
    }

    public function testRegistrationWithWeakPasswordIsRefusedInFrench(): void
    {
        $this->register(self::EMAIL, 'password');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'La force du mot de passe est trop faible.');
        self::assertSame(0, $this->countUsers());
    }

    public function testRegistrationWithInvalidCsrfTokenIsRefused(): void
    {
        $this->client->request('GET', '/inscription');
        $this->client->submitForm('Créer mon compte', [
            'registration[email]' => self::EMAIL,
            'registration[password]' => self::PASSWORD,
            'registration[_token]' => 'invalide',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Le jeton CSRF est invalide.');
        self::assertSame(0, $this->countUsers());
    }

    public function testLoginWithWrongPasswordShowsInvalidCredentials(): void
    {
        $this->createUser();

        $this->logIn(self::EMAIL, 'wrong-Password-99');

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Identifiants invalides');
        self::assertInputValueSame('email', self::EMAIL);
        self::assertSelectorExists('nav ul[data-menu="anonymous"]');
    }

    public function testLoginWithUnknownEmailShowsInvalidCredentials(): void
    {
        $this->logIn('nobody@example.com', self::PASSWORD);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Identifiants invalides');
    }

    public function testLoginRedirectsToConversion(): void
    {
        $this->createUser();

        $this->logIn(self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('/conversion');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Conversion');
    }

    public function testLoginWithInvalidCsrfTokenIsRefused(): void
    {
        $this->createUser();

        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', [
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
            '_csrf_token' => 'invalide',
        ]);

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Jeton CSRF invalide');
        $this->client->request('GET', '/conversion');
        self::assertResponseRedirects('/connexion');
    }

    public function testConversionPageRequiresSession(): void
    {
        $this->client->request('GET', '/conversion');

        self::assertResponseRedirects('/connexion');
    }

    public function testLogoutRedirectsToLoginPage(): void
    {
        $this->createUser();
        $this->logIn(self::EMAIL, self::PASSWORD);
        $this->client->followRedirect();

        $this->client->submitForm('Se déconnecter');

        self::assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextSame('h1', 'Connexion');
        self::assertSelectorExists('nav ul[data-menu="anonymous"]');
        $this->client->request('GET', '/conversion');
        self::assertResponseRedirects('/connexion');
    }

    public function testLogoutRequiresPostWithValidCsrfToken(): void
    {
        $this->createUser();
        $this->logIn(self::EMAIL, self::PASSWORD);

        $this->client->request('GET', '/deconnexion');
        self::assertResponseStatusCodeSame(405);

        $this->client->request('POST', '/deconnexion', ['_csrf_token' => 'invalide']);
        self::assertResponseStatusCodeSame(403);

        // Toujours connecté
        $this->client->request('GET', '/conversion');
        self::assertResponseIsSuccessful();
    }

    public function testMenuLinksFollowAuthenticationState(): void
    {
        $this->client->request('GET', '/');
        self::assertSame(['Accueil', 'Connexion', 'Inscription'], $this->menuLinks('anonymous'));
        self::assertSelectorNotExists('nav form');

        $this->createUser();
        $this->logIn(self::EMAIL, self::PASSWORD);
        $this->client->request('GET', '/');

        self::assertSame(['Accueil', 'Conversion', 'Historique'], $this->menuLinks('authenticated'));
        self::assertSelectorExists('nav ul[data-menu="authenticated"] form[method="post"][action="/deconnexion"] input[name="_csrf_token"]');
        self::assertSelectorTextSame('nav ul[data-menu="authenticated"] form button[type="submit"]', 'Se déconnecter');
    }

    /**
     * @return list<string>
     */
    private function menuLinks(string $menu): array
    {
        return $this->client->getCrawler()
            ->filter(\sprintf('nav ul[data-menu="%s"] a', $menu))
            ->each(static fn($link): string => $link->text());
    }

    private function register(string $email, string $password): void
    {
        $this->client->request('GET', '/inscription');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Créer mon compte', [
            'registration[email]' => $email,
            'registration[password]' => $password,
        ]);
    }

    private function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Se connecter', ['email' => $email, 'password' => $password]);
    }

    private function createUser(): void
    {
        $this->client->jsonRequest('POST', '/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
    }

    private function countUsers(): int
    {
        $count = self::getContainer()->get(Connection::class)
            ->fetchOne('SELECT COUNT(*) FROM users WHERE email = ?', [self::EMAIL]);
        self::assertIsScalar($count);

        return (int) $count;
    }

    private function exchangeRatesCache(): CacheItemPoolInterface
    {
        return KernelServices::cachePool('cache.exchange_rates');
    }

    /**
     * Les tests d'intégration supposent une table users vide : seul l'utilisateur de ce test est supprimé.
     */
    private function deleteUser(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        // Garde-fou : jamais de suppression hors d'une base de test
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(\sprintf('Refus de supprimer : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM users WHERE email = ?', [self::EMAIL]);
    }
}
