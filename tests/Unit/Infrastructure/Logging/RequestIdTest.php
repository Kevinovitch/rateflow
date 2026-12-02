<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Logging;

use App\Infrastructure\Logging\RequestId;
use App\Infrastructure\Logging\RequestIdProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestIdTest extends TestCase
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedIds(): iterable
    {
        yield 'court' => ['abc'];
        yield 'uuid' => ['0f8fad5b-d9cb-469f-a165-70867728950e'];
        yield 'trace AWS' => ['Root-1-67891233-abcdef012345678912345678'];
        yield 'points et soulignés' => ['web.1_a'];
        yield '128 caractères' => [str_repeat('a', 128)];
    }

    #[DataProvider('acceptedIds')]
    public function testValidReceivedIdIsKept(string $received): void
    {
        $requestId = new RequestId();

        self::assertSame($received, $requestId->start($received));
        self::assertSame($received, $requestId->current());
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function refusedIds(): iterable
    {
        yield 'absent' => [null];
        yield 'vide' => [''];
        yield '129 caractères' => [str_repeat('a', 129)];
        yield 'espace' => ['a b'];
        yield 'retour à la ligne final' => ["abc\n"];
        yield 'guillemet' => ['a"b'];
        yield 'deux-points' => ['a:b'];
        yield 'commence par un point' => ['.abc'];
        yield 'non ASCII' => ['é'];
    }

    #[DataProvider('refusedIds')]
    public function testMissingOrInvalidIdIsReplacedByAUuid(?string $received): void
    {
        $requestId = new RequestId();

        $generated = $requestId->start($received);

        self::assertMatchesRegularExpression(self::UUID, $generated);
        self::assertSame($generated, $requestId->current());
    }

    public function testEachGeneratedIdIsNew(): void
    {
        $requestId = new RequestId();

        self::assertNotSame($requestId->start(null), $requestId->start(null));
    }

    public function testResetForgetsTheId(): void
    {
        $requestId = new RequestId();
        $requestId->start('abc');

        $requestId->reset();

        self::assertNull($requestId->current());
    }

    public function testProcessorAddsTheIdToTheRecord(): void
    {
        $requestId = new RequestId();
        $requestId->start('abc');

        $record = (new RequestIdProcessor($requestId))($this->record());

        self::assertSame(['request_id' => 'abc'], $record->extra);
    }

    public function testProcessorLeavesTheRecordAloneOutsideARequest(): void
    {
        $record = (new RequestIdProcessor(new RequestId()))($this->record());

        self::assertSame([], $record->extra);
    }

    private function record(): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, 'message');
    }
}
