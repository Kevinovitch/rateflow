<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Double\HttpResponses;
use App\Tests\Integration\KernelServices;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Page de conversion du front (RFL-27) : les scénarios du ticket, puis les refus.
 *
 * Même commande que l'API (ConvertCurrencyCommand), sur le même bus. Frankfurter est simulé par
 * HttpResponses : la liste des devises par sa réponse réelle (tests/Fixtures/Frankfurter/currencies.json),
 * le taux EUR → USD à 1.0850. Le pool cache.exchange_rates et les tables users, refresh_tokens et
 * conversions sont vidés avant et après chaque test.
 */
final class WebConversionTest extends WebTestCase
{
    private const string EMAIL = 'web-conversion@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';
    private const string RATE_EUR_USD = '{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0850}';
    private const string RATES_UNAVAILABLE = 'Les taux de change sont momentanément indisponibles. Réessayez dans quelques instants.';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Un seul kernel pour tout le test : la doublure HTTP et le pool restent ceux du test
        $this->client->disableReboot();
        $this->clearTables();
        $this->cache()->clear();
        $this->logIn();
    }

    protected function tearDown(): void
    {
        $this->cache()->clear();
        $this->clearTables();

        parent::tearDown();
    }

    public function testConverts100EurToUsdAndShowsTheRateAndItsDate(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));

        $this->convert('100', 'EUR', 'USD');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-result] [data-converted]', '108,50 USD');
        self::assertSelectorTextSame('[data-result] [data-rate] data', '1,0850');
        self::assertSelectorExists('[data-result] [data-rate] data[value="1.085"]');
        self::assertSelectorTextSame('[data-result] [data-rate] time', '01/12/2026');
        self::assertSelectorExists('[data-result] [data-rate] time[datetime="2026-12-01"]');
        self::assertSelectorTextContains('[data-result]', '100 EUR = 108,50 USD');
        // Le formulaire garde la saisie, prêt pour une autre conversion
        self::assertInputValueSame('conversion[amount]', '100');

        // Liste des devises (formulaire), puis taux : la commande relit la liste depuis le cache
        $urls = array_column($this->httpResponses()->requests, 'url');
        self::assertCount(2, $urls);
        self::assertStringContainsString('/currencies', $urls[0]);
        self::assertStringContainsString('/rate/EUR/USD', $urls[1]);
    }

    public function testConversionIsRecordedInTheHistoryOfTheSessionUser(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));

        $this->convert('100', 'EUR', 'USD');

        self::assertResponseIsSuccessful();
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT c.source_amount::text, c.source_currency, c.converted_amount::text, c.converted_currency, c.rate::text, c.rate_date::text
               FROM conversions c JOIN users u ON u.id = c.user_id
              WHERE u.email = ?',
            [self::EMAIL],
        );
        self::assertSame([[
            'source_amount' => '100.0000',
            'source_currency' => 'EUR',
            'converted_amount' => '108.5000',
            'converted_currency' => 'USD',
            'rate' => '1.085000000000',
            'rate_date' => '2026-12-01',
        ]], $rows);
    }

    public function testFrenchDecimalCommaIsAccepted(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::RATE_EUR_USD));

        $this->convert('1234,50', 'EUR', 'USD');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-result]', "1\u{00A0}234,50 EUR = 1\u{00A0}339,43 USD");
    }

    public function testFormOffersTheCurrenciesOfTheCatalogWithEurToUsdByDefault(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $crawler = $this->client->request('GET', '/conversion');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Conversion');
        // Champ texte, jamais un champ nombre
        self::assertSelectorExists('input[type="text"][name="conversion[amount]"][inputmode="decimal"]');
        self::assertSelectorNotExists('input[type="number"]');
        self::assertSelectorTextSame('select[name="conversion[source]"] option[selected]', 'EUR — Euro');
        self::assertSelectorTextSame('select[name="conversion[target]"] option[selected]', 'USD — United States Dollar');
        $codes = $crawler->filter('select[name="conversion[source]"] option')->each(static fn($option): string => (string) $option->attr('value'));
        self::assertContains('JPY', $codes);
        // Plus publiée par la BCE : absente du catalogue, donc de la liste
        self::assertNotContains('RUB', $codes);
        self::assertSame($codes, $crawler->filter('select[name="conversion[target]"] option')->each(static fn($option): string => (string) $option->attr('value')));
    }

    public function testSwapButtonIsWiredToTheStimulusController(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->client->request('GET', '/conversion');

        // Faute de navigateur, le câblage Stimulus : swap#swap échange les deux listes (assets/controllers/swap_controller.js)
        self::assertSelectorExists('form[name="conversion"][data-controller="swap"]');
        self::assertSelectorExists('form[data-controller="swap"] select[name="conversion[source]"][data-swap-target="source"]');
        self::assertSelectorExists('form[data-controller="swap"] select[name="conversion[target]"][data-swap-target="target"]');
        self::assertSelectorExists('form[data-controller="swap"] button[type="button"][data-swap-target="button"][data-action="swap#swap"]');
        // Caché sans JavaScript : le contrôleur l'affiche en se connectant
        self::assertSelectorExists('button[data-action="swap#swap"][hidden]');

        $controller = file_get_contents(\dirname(__DIR__, 2) . '/assets/controllers/swap_controller.js');
        self::assertIsString($controller);
        self::assertStringContainsString("static targets = ['source', 'target', 'button'];", $controller);
        self::assertStringContainsString('[this.sourceTarget.value, this.targetTarget.value] = [this.targetTarget.value, this.sourceTarget.value];', $controller);
    }

    public function testSwappedCurrenciesConvertUsdToEur(): void
    {
        // Ce que le formulaire envoie après l'inversion : source USD, cible EUR
        $this->frankfurterAnswers(
            new MockResponse(self::currencies()),
            new MockResponse('{"date":"2026-12-01","base":"USD","quote":"EUR","rate":0.921658986175}'),
        );

        $this->convert('100', 'USD', 'EUR');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-result] [data-converted]', '92,17 EUR');
        // 12 décimales : ni tronqué ni arrondi
        self::assertSelectorTextSame('[data-result] [data-rate] data', '0,921658986175');
        self::assertSelectorTextSame('select[name="conversion[source]"] option[selected]', 'USD — United States Dollar');
        self::assertSelectorTextSame('select[name="conversion[target]"] option[selected]', 'EUR — Euro');
    }

    public function testNegativeAmountShowsAnErrorUnderTheAmountField(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert('-5', 'EUR', 'USD');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#conversion_amount + #conversion_amount_help + ul li', 'Le montant doit être strictement positif.');
        self::assertSelectorNotExists('[data-result]');
        self::assertSame(0, $this->conversionCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedAmounts(): iterable
    {
        yield 'vide' => ['', 'Cette valeur ne doit pas être vide.'];
        yield 'pas un nombre' => ['cent', 'Saisissez un nombre, par exemple 100 ou 12,50.'];
        yield 'trop de décimales' => ['100,123', 'Le montant a trop de décimales pour la devise EUR.'];
        yield 'au-delà du plafond' => ['1000000000,01', "Le montant ne doit pas dépasser 1\u{00A0}000\u{00A0}000\u{00A0}000 EUR."];
    }

    #[DataProvider('refusedAmounts')]
    public function testRefusedAmountsAreExplainedInFrenchUnderTheField(string $amount, string $message): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert($amount, 'EUR', 'USD');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#conversion_amount + #conversion_amount_help + ul li', $message);
        self::assertSame(0, $this->conversionCount());
    }

    public function testUnknownCurrencyShowsAnErrorUnderTheCurrencyField(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->convert('100', 'EUR', 'XYZ');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#conversion_target + ul li', 'Cette devise n\'est pas disponible pour la conversion.');
        self::assertSelectorNotExists('#conversion_source + ul');
        self::assertSame(0, $this->conversionCount());
    }

    public function testPairThatTheSourceDoesNotQuoteShowsAnErrorUnderTheTarget(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse(self::fixture('not-found.json'), ['http_code' => 404]));

        $this->convert('100', 'EUR', 'USD');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#conversion_target + ul li', 'Aucun taux n\'est publié pour cette paire de devises.');
        self::assertSame(0, $this->conversionCount());
    }

    public function testFrankfurterDownWithoutCachedRateShowsThatRatesAreTemporarilyUnavailable(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()), new MockResponse('', ['http_code' => 503]));

        $this->convert('100', 'EUR', 'USD');

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextSame('[role="alert"][data-unavailable] p', self::RATES_UNAVAILABLE);
        // Le formulaire reste là, saisie comprise, pour réessayer
        self::assertInputValueSame('conversion[amount]', '100');
        self::assertSelectorNotExists('[data-result]');
        self::assertSame(0, $this->conversionCount());
    }

    public function testFrankfurterDownWithEmptyCacheShowsTheMessageInsteadOfTheForm(): void
    {
        $this->frankfurterAnswers(new MockResponse('', ['http_code' => 503]));

        $this->client->request('GET', '/conversion');

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextSame('h1', 'Conversion');
        self::assertSelectorTextSame('[role="alert"][data-unavailable] p', self::RATES_UNAVAILABLE);
        self::assertSelectorNotExists('form[name="conversion"]');
    }

    public function testInvalidCsrfTokenIsRefused(): void
    {
        $this->frankfurterAnswers(new MockResponse(self::currencies()));

        $this->client->request('POST', '/conversion', ['conversion' => ['amount' => '100', 'source' => 'EUR', 'target' => 'USD', '_token' => 'invalide']]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="conversion"]', 'Le jeton CSRF est invalide.');
        self::assertCount(1, $this->httpResponses()->requests);
        self::assertSame(0, $this->conversionCount());
    }

    private function convert(string $amount, string $source, string $target): void
    {
        $crawler = $this->client->request('GET', '/conversion');
        self::assertResponseIsSuccessful();
        // Sans validation du Crawler : une devise absente des listes est envoyée telle quelle
        $form = $crawler->selectButton('Convertir')->form()->disableValidation();
        $this->client->submit($form, [
            'conversion[amount]' => $amount,
            'conversion[source]' => $source,
            'conversion[target]' => $target,
        ]);
    }

    private function logIn(): void
    {
        $this->client->jsonRequest('POST', '/api/v1/register', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/conversion');
    }

    private function frankfurterAnswers(MockResponse ...$responses): void
    {
        $this->httpResponses()->respondWith(...$responses);
    }

    private function httpResponses(): HttpResponses
    {
        return KernelServices::get(HttpResponses::class);
    }

    private function cache(): CacheItemPoolInterface
    {
        return KernelServices::cachePool('cache.exchange_rates');
    }

    private static function currencies(): string
    {
        return self::fixture('currencies.json');
    }

    private static function fixture(string $name): string
    {
        $content = file_get_contents(\dirname(__DIR__) . '/Fixtures/Frankfurter/' . $name);
        self::assertIsString($content);

        return $content;
    }

    private function conversionCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM conversions');
        self::assertIsInt($count);

        return $count;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clearTables(): void
    {
        $connection = $this->connection();
        // Garde-fou : jamais de suppression hors d'une base de test
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(\sprintf('Refus de vider : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM conversions');
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
