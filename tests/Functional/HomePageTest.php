<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Infrastructure\Security\SecurityUserProvider;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Layout Twig et page d'accueil du front (RFL-25) : Pico.css et Stimulus servis par AssetMapper,
 * messages flash et menu selon l'état de connexion.
 */
final class HomePageTest extends WebTestCase
{
    private const string EMAIL = 'layout@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->deleteUser();

        parent::tearDown();
    }

    public function testHomePageIsRenderedWithLayout(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        self::assertSame('fr', $crawler->filter('html')->attr('lang'));
        self::assertPageTitleSame('Accueil — RateFlow');
        self::assertSelectorTextSame('header nav strong', 'RateFlow');
        self::assertSelectorExists('nav[aria-label="Navigation principale"]');
        self::assertSelectorExists('main#contenu');
        self::assertSelectorExists('a.skip-link[href="#contenu"]');
        self::assertSelectorExists('footer');
        self::assertSelectorTextSame('h1', 'RateFlow');
        self::assertSelectorExists('main a[href="/api/v1/docs"]');
    }

    public function testAssetsComeFromImportmapAndAreServedLocally(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="stylesheet"][href^="/assets/vendor/@picocss/pico/css/pico.min-"]');

        $importmap = json_decode($crawler->filter('script[type="importmap"]')->text(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($importmap);
        self::assertIsArray($importmap['imports'] ?? null);
        self::assertArrayHasKey('app', $importmap['imports']);
        self::assertArrayHasKey('@hotwired/stimulus', $importmap['imports']);
        self::assertArrayHasKey('/assets/controllers/flash_controller.js', $importmap['imports']);

        // Aucun CDN à l'exécution : pas même le polyfill es-module-shims
        self::assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('jspm.io', (string) $this->client->getResponse()->getContent());
    }

    public function testFlashMessagesAreDisplayedAndClosable(): void
    {
        $this->addFlashes(['success' => ['Conversion enregistrée.'], 'error' => ['Devise inconnue.']]);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.flash-success[role="status"] p', 'Conversion enregistrée.');
        self::assertSelectorTextSame('.flash-error[role="alert"] p', 'Devise inconnue.');
        self::assertSelectorCount(2, '[data-controller="flash"] button[type="button"][data-action="flash#close"][aria-label="Fermer le message"]');

        // Un message flash ne s'affiche qu'une fois
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.flash');
    }

    public function testMenuForAnonymousVisitor(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav ul[data-menu="anonymous"]');
        self::assertSelectorNotExists('nav ul[data-menu="authenticated"]');
        self::assertSelectorTextSame('nav ul[data-menu="anonymous"] a[aria-current="page"][href="/"]', 'Accueil');
    }

    public function testMenuForAuthenticatedUser(): void
    {
        $this->client->jsonRequest('POST', '/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $user = self::getContainer()->get(SecurityUserProvider::class)->loadUserByIdentifier(self::EMAIL);
        $this->client->loginUser($user, 'main');

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav ul[data-menu="authenticated"]');
        self::assertSelectorNotExists('nav ul[data-menu="anonymous"]');
        self::assertSelectorTextSame('nav ul[data-menu="authenticated"] a[href="/"]', 'Accueil');
        self::assertSelectorTextContains('nav ul[data-menu="authenticated"]', 'Connecté : ' . self::EMAIL);
    }

    /**
     * Pose des messages flash dans une session, comme le ferait une page avant une redirection.
     *
     * @param array<string, list<string>> $flashes
     */
    private function addFlashes(array $flashes): void
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        foreach ($flashes as $type => $messages) {
            foreach ($messages as $message) {
                $session->getFlashBag()->add($type, $message);
            }
        }
        $session->save();

        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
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
