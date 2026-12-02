<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\ExchangeRate\Frankfurter;

use App\Domain\Money\Currency;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterCurrencyCatalog;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterExchangeRateProvider;
use App\Infrastructure\ExchangeRate\Frankfurter\FrankfurterRateHistoryProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Garde-fou de RFL-48 (ADR 0013) : la configuration et les adaptateurs restent sur l'API v2 de
 * Frankfurter, restreinte à la BCE. L'API v1, dépréciée, ne doit pas revenir par un copier-coller,
 * et une requête sans providers=ecb servirait des taux mélangés de 112 sources.
 */
final class FrankfurterApiVersionTest extends TestCase
{
    /** Une URL ou un chemin de la v1 : « api.frankfurter.dev/v1 », « /v1/latest »... */
    private const string V1_PATTERN = '#frankfurter\.dev/v1\b|/v1/(?:latest|currencies)\b|[\'"]v1/#i';

    /**
     * @return iterable<string, array{string}>
     */
    public static function frankfurterFiles(): iterable
    {
        $root = \dirname(__DIR__, 5);
        $files = [
            ...glob($root . '/.env*') ?: [],
            $root . '/docker/prod/env.local.php',
            $root . '/config/packages/framework.yaml',
            $root . '/config/services.yaml',
            ...glob($root . '/config/packages/*/framework.yaml') ?: [],
            ...glob($root . '/src/Infrastructure/ExchangeRate/Frankfurter/*.php') ?: [],
        ];

        foreach ($files as $file) {
            yield substr($file, \strlen($root) + 1) => [$file];
        }
    }

    #[DataProvider('frankfurterFiles')]
    public function testNoFrankfurterV1UrlInConfigurationOrAdapters(string $file): void
    {
        $content = file_get_contents($file);
        self::assertIsString($content, $file);

        self::assertDoesNotMatchRegularExpression(self::V1_PATTERN, $content, sprintf('%s points to the deprecated Frankfurter v1 API.', $file));
    }

    public function testCoversTheConfigurationAndBothAdapters(): void
    {
        $files = array_keys(iterator_to_array(self::frankfurterFiles()));

        foreach (['.env', 'docker/prod/env.local.php', 'config/packages/framework.yaml', 'src/Infrastructure/ExchangeRate/Frankfurter/FrankfurterExchangeRateProvider.php', 'src/Infrastructure/ExchangeRate/Frankfurter/FrankfurterCurrencyCatalog.php', 'src/Infrastructure/ExchangeRate/Frankfurter/FrankfurterRateHistoryProvider.php'] as $expected) {
            self::assertContains($expected, $files);
        }
    }

    public function testDefaultBaseUrisPointToV2(): void
    {
        $root = \dirname(__DIR__, 5);

        $dotenv = file_get_contents($root . '/.env');
        self::assertIsString($dotenv);
        self::assertMatchesRegularExpression('#^FRANKFURTER_BASE_URI=https://api\.frankfurter\.dev/v2/$#m', $dotenv);

        $production = require $root . '/docker/prod/env.local.php';
        self::assertIsArray($production);
        self::assertSame('https://api.frankfurter.dev/v2/', $production['FRANKFURTER_BASE_URI'] ?? null);
    }

    public function testBothAdaptersSendProvidersEcb(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return str_contains($url, '/currencies')
                ? new MockResponse('[{"iso_code":"EUR","name":"Euro","type":"currency","end_date":"2026-12-01"}]')
                : new MockResponse('{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}');
        }, 'https://api.frankfurter.dev/v2/');

        (new FrankfurterExchangeRateProvider($client))->rateFor(Currency::of('EUR'), Currency::of('USD'));
        (new FrankfurterCurrencyCatalog($client))->currencies();

        self::assertCount(2, $urls);
        foreach ($urls as $url) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            self::assertSame(['providers' => 'ecb'], $query, $url);
        }
    }

    public function testRateHistoryAdapterSendsProvidersEcb(): void
    {
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('[{"date":"2026-12-01","base":"EUR","quote":"USD","rate":1.0907}]');
        }, 'https://api.frankfurter.dev/v2/');

        $day = new \DateTimeImmutable('2026-12-01');
        (new FrankfurterRateHistoryProvider($client))->ratesBetween(Currency::of('EUR'), Currency::of('USD'), $day, $day);

        self::assertCount(1, $urls);
        self::assertStringStartsWith('https://api.frankfurter.dev/v2/rates?', $urls[0]);
        parse_str((string) parse_url($urls[0], \PHP_URL_QUERY), $query);
        self::assertSame('ecb', $query['providers'] ?? null, $urls[0]);
    }

    public function testEveryClientCallInTheAdaptersCarriesTheEcbScope(): void
    {
        foreach (['FrankfurterExchangeRateProvider', 'FrankfurterCurrencyCatalog', 'FrankfurterRateHistoryProvider'] as $adapter) {
            $source = file_get_contents(\dirname(__DIR__, 5) . '/src/Infrastructure/ExchangeRate/Frankfurter/' . $adapter . '.php');
            self::assertIsString($source);

            $requests = substr_count($source, '$this->client->request(');
            self::assertGreaterThan(0, $requests, $adapter);
            // Chaque appel au client porte la portée BCE
            self::assertSame($requests, substr_count($source, "'query' => FrankfurterApi::QUERY"), sprintf('%s sends a request without providers=ecb.', $adapter));
        }
    }
}
