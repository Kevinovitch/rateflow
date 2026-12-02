<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\History;

use App\Application\Conversion\ConversionPerformed;
use App\Application\History\RecordConversionOnConversionPerformed;
use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use App\Tests\Double\InMemoryConversionHistory;
use App\Tests\Double\SpyLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

final class RecordConversionOnConversionPerformedTest extends TestCase
{
    private const string USER = '0b4f8a6e-5c1d-4e2f-9a3b-7c6d5e4f3a2b';

    public function testRecordsTheConversionOfTheEvent(): void
    {
        $history = new InMemoryConversionHistory();
        $logger = new SpyLogger();
        $event = self::event('100', 'EUR', '108.50', 'USD', '1.085');

        (new RecordConversionOnConversionPerformed($history, $logger))($event);

        self::assertCount(1, $history->recorded);
        $conversion = $history->recorded[0];
        self::assertTrue($conversion->userId()->equals($event->userId));
        self::assertTrue($conversion->source()->equals($event->source));
        self::assertTrue($conversion->converted()->equals($event->converted));
        self::assertSame('1.085', $conversion->rate());
        self::assertSame($event->rateDate, $conversion->rateDate());
        self::assertSame($event->occurredAt, $conversion->performedAt());
        self::assertSame([], $logger->records);
    }

    public function testRecordsSameCurrencyAtRateOne(): void
    {
        $history = new InMemoryConversionHistory();

        (new RecordConversionOnConversionPerformed($history, new SpyLogger()))(self::event('100', 'EUR', '100', 'EUR', '1'));

        self::assertCount(1, $history->recorded);
        self::assertSame('1', $history->recorded[0]->rate());
    }

    public function testFailureOfTheHistoryIsLoggedNotRethrown(): void
    {
        $logger = new SpyLogger();
        $history = new class implements ConversionHistory {
            public function nextIdentity(): ConversionId
            {
                return ConversionId::fromString('5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37');
            }

            public function record(Conversion $conversion): void
            {
                throw new \RuntimeException('Failing row contains (100.00, 108.50, alice@example.com)');
            }
        };

        (new RecordConversionOnConversionPerformed($history, $logger))(self::event('100', 'EUR', '108.50', 'USD', '1.085'));

        self::assertCount(1, $logger->records);
        $record = $logger->records[0];
        self::assertSame(LogLevel::ERROR, $record['level']);
        self::assertSame('Conversion not recorded in the history: {exception_class}.', $record['message']);
        self::assertSame([
            'conversion_id' => '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37',
            'user_id' => self::USER,
            'source_currency' => 'EUR',
            'target_currency' => 'USD',
            'rate_date' => '2026-12-01',
            'performed_at' => '2026-12-02T09:15:00+00:00',
            'exception_class' => \RuntimeException::class,
        ], $record['context']);
        // Ni montant ni message d'exception : ce dernier peut reprendre la ligne refusée
        self::assertStringNotContainsString('108.50', serialize($record));
        self::assertStringNotContainsString('alice@example.com', serialize($record));
    }

    public function testFailureBeforeAnIdentityIsGivenIsLoggedToo(): void
    {
        $logger = new SpyLogger();
        $history = new class implements ConversionHistory {
            public function nextIdentity(): ConversionId
            {
                throw new \LogicException('No identity available.');
            }

            public function record(Conversion $conversion): void {}
        };

        (new RecordConversionOnConversionPerformed($history, $logger))(self::event('100', 'EUR', '108.50', 'USD', '1.085'));

        self::assertCount(1, $logger->records);
        self::assertArrayHasKey('conversion_id', $logger->records[0]['context']);
        self::assertNull($logger->records[0]['context']['conversion_id']);
        self::assertSame(\LogicException::class, $logger->records[0]['context']['exception_class'] ?? null);
    }

    public function testInvalidRateInTheEventIsLoggedNotRethrown(): void
    {
        $history = new InMemoryConversionHistory();
        $logger = new SpyLogger();

        // Taux à 13 décimales : la conversion refuse de l'enregistrer, la requête n'en souffre pas
        (new RecordConversionOnConversionPerformed($history, $logger))(self::event('100', 'EUR', '108.50', 'USD', '1.0850000000001'));

        self::assertSame([], $history->recorded);
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
    }

    private static function event(string $amount, string $source, string $converted, string $target, string $rate): ConversionPerformed
    {
        return new ConversionPerformed(
            UserId::fromString(self::USER),
            Money::of($amount, Currency::of($source)),
            Money::of($converted, Currency::of($target)),
            $rate,
            new \DateTimeImmutable('2026-12-01', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-02 09:15:00', new \DateTimeZone('UTC')),
        );
    }
}
