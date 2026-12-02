<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\UI\Web\HistoryController;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Page d'historique du front (RFL-28) : même query que GET /api/v1/conversions (ListConversions),
 * 10 conversions par page, en session (firewall main).
 *
 * Les conversions sont insérées directement dans la table conversions, à des instants choisis ; les
 * tables users, refresh_tokens et conversions sont vidées avant et après chaque test (base de test dédiée).
 */
final class HistoryPageTest extends WebTestCase
{
    private const string ALICE = 'alice-web@example.com';
    private const string BOB = 'bob-web@example.com';
    private const string PASSWORD = 'correct-Horse-battery-42';
    private const string NBSP = "\u{00A0}";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearTables();
    }

    protected function tearDown(): void
    {
        $this->clearTables();

        parent::tearDown();
    }

    /**
     * Scénario : 25 conversions, visite de /historique → les 10 plus récentes et une pagination.
     */
    public function testShowsTheTenMostRecentConversionsWithPagination(): void
    {
        $this->logIn(self::ALICE);
        // Conversion n° i à 2026-11-20 10:i UTC, de i × 100 EUR : la n° 25 est la plus récente
        for ($i = 1; $i <= 25; ++$i) {
            $this->insertConversion(self::ALICE, \sprintf('%d.00', $i * 100), 'EUR', '1.00', 'USD', '1.085', \sprintf('2026-11-20 10:%02d:00+00', $i));
        }

        $this->client->request('GET', '/historique');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Historique');
        self::assertSame(['2 500,00 EUR', '2 400,00 EUR', '2 300,00 EUR', '2 200,00 EUR', '2 100,00 EUR', '2 000,00 EUR', '1 900,00 EUR', '1 800,00 EUR', '1 700,00 EUR', '1 600,00 EUR'], $this->sourceAmounts());
        self::assertSelectorTextSame('[data-history="page"]', 'Page 1 sur 3 · 25 conversions');
        self::assertSame([], $this->paginationLinks('prev'));
        self::assertSame(['/historique?page=2'], $this->paginationLinks('next'));

        $this->client->clickLink('Suivant');

        self::assertResponseIsSuccessful();
        self::assertSame(['1 500,00 EUR', '1 400,00 EUR', '1 300,00 EUR', '1 200,00 EUR', '1 100,00 EUR', '1 000,00 EUR', '900,00 EUR', '800,00 EUR', '700,00 EUR', '600,00 EUR'], $this->sourceAmounts());
        self::assertSelectorTextSame('[data-history="page"]', 'Page 2 sur 3 · 25 conversions');
        self::assertSame(['/historique?page=1'], $this->paginationLinks('prev'));
        self::assertSame(['/historique?page=3'], $this->paginationLinks('next'));

        $this->client->clickLink('Suivant');

        self::assertSame(['500,00 EUR', '400,00 EUR', '300,00 EUR', '200,00 EUR', '100,00 EUR'], $this->sourceAmounts());
        self::assertSame([], $this->paginationLinks('next'));
    }

    /**
     * Scénario : filtre sur la devise source EUR → seulement mes conversions depuis EUR ; les liens
     * de pagination gardent les filtres.
     */
    public function testSourceFilterKeepsOnlyThatCurrencyAndPaginationKeepsFilters(): void
    {
        $this->logIn(self::ALICE);
        for ($i = 1; $i <= 12; ++$i) {
            $this->insertConversion(self::ALICE, \sprintf('%d.00', $i), 'EUR', '1.00', 'USD', '1.085', \sprintf('2026-11-20 10:%02d:00+00', $i));
        }
        $this->insertConversion(self::ALICE, '50.00', 'USD', '46.08', 'EUR', '0.921658986175', '2026-11-20 11:00:00+00');
        $this->insertConversion(self::ALICE, '60.00', 'GBP', '68.70', 'EUR', '1.145', '2026-11-20 11:01:00+00');

        $this->client->request('GET', '/historique');
        $this->client->submitForm('Filtrer', ['source' => 'eur'], 'GET');

        self::assertResponseIsSuccessful();
        self::assertInputValueSame('source', 'EUR');
        self::assertCount(10, $this->sourceAmounts());
        foreach ($this->sourceAmounts() as $amount) {
            self::assertStringEndsWith(' EUR', $amount);
        }
        self::assertSelectorTextSame('[data-history="page"]', 'Page 1 sur 2 · 12 conversions');
        self::assertSame(['/historique?source=EUR&page=2'], $this->paginationLinks('next'));

        $this->client->request('GET', '/historique?source=EUR&target=USD&page=2');

        self::assertSame(['2,00 EUR', '1,00 EUR'], $this->sourceAmounts());
        self::assertSame(['/historique?source=EUR&target=USD&page=1'], $this->paginationLinks('prev'));
        self::assertInputValueSame('target', 'USD');
    }

    /**
     * Scénario : aucune conversion → un lien vers la page de conversion.
     */
    public function testEmptyHistoryLinksToTheConversionPage(): void
    {
        $this->logIn(self::ALICE);

        $this->client->request('GET', '/historique');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-history="empty"]', 'Vous n\'avez encore fait aucune conversion.');
        self::assertSelectorExists('[data-history="empty"] a[href="/conversion"]');
        self::assertSelectorNotExists('table');
        self::assertSelectorNotExists('nav.pagination');
    }

    public function testFilterWithoutResultSaysSoAndLinksToTheConversionPage(): void
    {
        $this->logIn(self::ALICE);
        $this->insertConversion(self::ALICE, '1.00', 'EUR', '1.09', 'USD', '1.085', '2026-11-20 10:00:00+00');

        $this->client->request('GET', '/historique?source=CHF');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-history="empty"]', 'Aucune conversion ne correspond à ces filtres.');
        self::assertSelectorExists('[data-history="empty"] a[href="/conversion"]');
    }

    public function testConversionsOfAnotherUserAreNeverVisible(): void
    {
        $this->createUser(self::BOB);
        $this->insertConversion(self::BOB, '999.00', 'EUR', '1083.92', 'USD', '1.085', '2026-11-20 10:00:00+00');
        $this->logIn(self::ALICE);
        $this->insertConversion(self::ALICE, '1.00', 'EUR', '1.09', 'USD', '1.085', '2026-11-20 09:00:00+00');

        $this->client->request('GET', '/historique?source=EUR');

        self::assertSame(['1,00 EUR'], $this->sourceAmounts());
        self::assertSelectorTextSame('[data-history="page"]', 'Page 1 sur 1 · 1 conversion');
        self::assertStringNotContainsString('999', (string) $this->client->getResponse()->getContent());
    }

    public function testRowShowsParisTimeFrenchAmountsRateWithFourDecimalsAndRateDate(): void
    {
        $this->logIn(self::ALICE);
        // 23:30 UTC en novembre : 00:30 le lendemain à Paris (UTC+1)
        $this->insertConversion(self::ALICE, '1234567.89', 'EUR', '1339506.16', 'USD', '1.085', '2026-11-20 23:30:00+00', '2026-11-20');
        // Heure d'été : 22:30 UTC le 1er juillet, 00:30 le 2 juillet à Paris (UTC+2) ; taux jamais tronqué
        $this->insertConversion(self::ALICE, '1000000.00', 'IDR', '16234', 'JPY', '0.016234000001', '2026-07-01 22:30:00+00', '2026-07-01');

        $this->client->request('GET', '/historique');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [
                ['21/11/2026 00:30', '1 234 567,89 EUR', '1 339 506,16 USD', '1,0850', '20/11/2026'],
                ['02/07/2026 00:30', '1 000 000,00 IDR', '16 234 JPY', '0,016234000001', '01/07/2026'],
            ],
            $this->rows(),
        );
        self::assertSame(['Date', 'Montant source', 'Montant converti', 'Taux', 'Date du taux'], $this->client->getCrawler()->filter('thead th')->each(static fn($th): string => $th->text()));
        // Espace insécable U+00A0 entre les milliers
        self::assertStringContainsString('1' . self::NBSP . '234' . self::NBSP . '567,89', (string) $this->client->getResponse()->getContent());
    }

    public function testPageBeyondTheLastShowsACleanEmptyList(): void
    {
        $this->logIn(self::ALICE);
        for ($i = 1; $i <= 12; ++$i) {
            $this->insertConversion(self::ALICE, \sprintf('%d.00', $i), 'EUR', '1.00', 'USD', '1.085', \sprintf('2026-11-20 10:%02d:00+00', $i));
        }

        $this->client->request('GET', '/historique?source=EUR&page=7');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('table');
        self::assertSelectorTextContains('[data-history="beyond-last-page"]', 'Cette page ne contient aucune conversion');
        self::assertSelectorExists('[data-history="beyond-last-page"] a[href="/historique?source=EUR&page=2"]');
        self::assertSelectorTextSame('[data-history="page"]', '12 conversions');
        // Précédent mène à la dernière page, pas à la page 6 (vide elle aussi)
        self::assertSame(['/historique?source=EUR&page=2'], $this->paginationLinks('prev'));
        self::assertSame([], $this->paginationLinks('next'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('invalidParameters')]
    public function testInvalidParametersShowAMessageNeverAServerError(array $parameters, string $message): void
    {
        $this->logIn(self::ALICE);
        $this->insertConversion(self::ALICE, '1.00', 'EUR', '1.09', 'USD', '1.085', '2026-11-20 10:00:00+00');

        $this->client->request('GET', '/historique', $parameters);

        self::assertResponseStatusCodeSame(400);
        self::assertSelectorTextSame('[data-history="error"] p', $message);
        self::assertSelectorNotExists('table');
        self::assertSelectorExists('form[role="search"]');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidParameters(): iterable
    {
        yield 'page 0' => [['page' => '0'], HistoryController::INVALID_PAGE];
        yield 'page négative' => [['page' => '-1'], HistoryController::INVALID_PAGE];
        yield 'page non numérique' => [['page' => 'abc'], HistoryController::INVALID_PAGE];
        yield 'page décimale' => [['page' => '1.5'], HistoryController::INVALID_PAGE];
        yield 'page trop grande' => [['page' => '99999999999999999999'], HistoryController::INVALID_PAGE];
        yield 'page en tableau' => [['page' => ['2']], HistoryController::INVALID_PARAMETERS];
        yield 'source en tableau' => [['source' => ['EUR']], HistoryController::INVALID_PARAMETERS];
    }

    public function testEmptyParametersAreIgnored(): void
    {
        $this->logIn(self::ALICE);
        $this->insertConversion(self::ALICE, '1.00', 'EUR', '1.09', 'USD', '1.085', '2026-11-20 10:00:00+00');

        $this->client->request('GET', '/historique?page=&source=&target=');

        self::assertResponseIsSuccessful();
        self::assertSame(['1,00 EUR'], $this->sourceAmounts());
    }

    public function testRequiresSession(): void
    {
        $this->client->request('GET', '/historique');

        self::assertResponseRedirects('/connexion');
    }

    public function testMenuLinkIsCurrentOnTheHistoryPage(): void
    {
        $this->logIn(self::ALICE);

        $this->client->request('GET', '/historique');

        self::assertSelectorTextSame('nav ul[data-menu="authenticated"] a[aria-current="page"]', 'Historique');
    }

    /**
     * @return list<string>
     */
    private function sourceAmounts(): array
    {
        return array_column($this->rows(), 1);
    }

    /**
     * Cellules du tableau, espaces insécables remplacés par des espaces pour la lisibilité des attentes.
     *
     * @return list<list<string>>
     */
    private function rows(): array
    {
        return $this->client->getCrawler()->filter('table[data-history="conversions"] tbody tr')->each(
            static fn($row): array => $row->filter('td')->each(
                static fn($cell): string => str_replace(self::NBSP, ' ', $cell->text()),
            ),
        );
    }

    /**
     * @return list<string>
     */
    private function paginationLinks(string $rel): array
    {
        return $this->client->getCrawler()
            ->filter(\sprintf('nav.pagination a[rel="%s"]', $rel))
            ->each(static fn($link): string => (string) $link->attr('href'));
    }

    private function logIn(string $email): void
    {
        $this->createUser($email);
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/conversion');
    }

    private function createUser(string $email): void
    {
        $this->client->jsonRequest('POST', '/api/v1/register', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(201);
    }

    private function insertConversion(
        string $email,
        string $sourceAmount,
        string $source,
        string $convertedAmount,
        string $target,
        string $rate,
        string $performedAt,
        string $rateDate = '2026-11-19',
    ): void {
        $userId = $this->connection()->fetchOne('SELECT id::text FROM users WHERE email = ?', [$email]);
        self::assertIsString($userId);

        $this->connection()->insert('conversions', [
            'id' => Uuid::v7()->toRfc4122(),
            'user_id' => $userId,
            'source_amount' => $sourceAmount,
            'source_currency' => $source,
            'converted_amount' => $convertedAmount,
            'converted_currency' => $target,
            'rate' => $rate,
            'rate_date' => $rateDate,
            'performed_at' => $performedAt,
        ]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function clearTables(): void
    {
        // Garde-fou : les DELETE sans WHERE ne doivent jamais viser une autre base que celle des tests
        $connection = $this->connection();
        $database = (string) $connection->getDatabase();
        if (1 !== preg_match('/_test\d*$/', $database)) {
            self::fail(\sprintf('Refus de vider les tables : la base "%s" n\'est pas une base de test.', $database));
        }
        $connection->executeStatement('DELETE FROM conversions');
        $connection->executeStatement('DELETE FROM refresh_tokens');
        $connection->executeStatement('DELETE FROM users');
    }
}
