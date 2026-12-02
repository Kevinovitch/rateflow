<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Bus;

use App\Application\Bus\Event;
use App\Application\Conversion\ConversionPerformed;
use App\Application\History\RecordConversionOnConversionPerformed;
use App\Domain\Conversion\Conversion;
use App\Domain\Conversion\ConversionHistory;
use App\Domain\Conversion\ConversionId;
use App\Domain\Money\Currency;
use App\Domain\Money\Money;
use App\Domain\User\UserId;
use App\Infrastructure\Bus\MessengerEventBus;
use App\Tests\Double\InMemoryConversionHistory;
use App\Tests\Double\SpyLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * Bus Messenger réel (middleware handle_message, allow_no_handlers comme event.bus), sans conteneur.
 */
final class MessengerEventBusTest extends TestCase
{
    public function testPublishingWithoutListenerIsNotAnError(): void
    {
        $bus = self::busWith([]);

        $bus->publish(self::event());

        $this->addToAssertionCount(1);
    }

    public function testEveryListenerReceivesTheEventOnce(): void
    {
        $received = [];
        $event = self::event();
        $bus = self::busWith([
            // Alias distincts : Messenger ne remet pas deux fois un message à un handler de même nom
            new HandlerDescriptor(static function (ConversionPerformed $event) use (&$received): void {
                $received[] = ['first', $event];
            }, ['alias' => 'first']),
            new HandlerDescriptor(static function (ConversionPerformed $event) use (&$received): void {
                $received[] = ['second', $event];
            }, ['alias' => 'second']),
        ]);

        $bus->publish($event);

        self::assertSame([['first', $event], ['second', $event]], $received);
    }

    public function testRethrowsTheListenerExceptionUnwrapped(): void
    {
        $failure = new \RuntimeException('listener failed');
        $bus = self::busWith([static function (ConversionPerformed $event) use ($failure): never {
            throw $failure;
        }]);

        $this->expectExceptionObject($failure);

        $bus->publish(self::event());
    }

    public function testHistoryFailureIsNotRethrownSoOtherListenersStillRun(): void
    {
        // RFL-15 : l'écouteur de l'historique capture son propre échec, Messenger ne lève donc pas
        // HandlerFailedException et rien ne remonte au bus (ni, au-delà, au command.bus)
        $logger = new SpyLogger();
        $failingHistory = new class implements ConversionHistory {
            public function nextIdentity(): ConversionId
            {
                return (new InMemoryConversionHistory())->nextIdentity();
            }

            public function record(Conversion $conversion): void
            {
                throw new \RuntimeException('database is down');
            }
        };
        $received = [];
        $bus = self::busWith([
            new HandlerDescriptor(new RecordConversionOnConversionPerformed($failingHistory, $logger), ['alias' => 'history']),
            new HandlerDescriptor(static function (ConversionPerformed $event) use (&$received): void {
                $received[] = $event;
            }, ['alias' => 'other']),
        ]);
        $event = self::event();

        $bus->publish($event);

        self::assertSame([$event], $received);
        self::assertCount(1, $logger->records);
        self::assertSame(LogLevel::ERROR, $logger->records[0]['level']);
    }

    /**
     * @param list<HandlerDescriptor|callable(ConversionPerformed): void> $listeners
     */
    private static function busWith(array $listeners): MessengerEventBus
    {
        return new MessengerEventBus(new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([ConversionPerformed::class => $listeners]), allowNoHandlers: true),
        ]));
    }

    private static function event(): Event
    {
        $date = new \DateTimeImmutable('2026-12-02 09:15:00', new \DateTimeZone('UTC'));

        return new ConversionPerformed(
            UserId::fromString('0b4f8a6e-5c1d-4e2f-9a3b-7c6d5e4f3a2b'),
            Money::of('100', Currency::of('EUR')),
            Money::of('108.50', Currency::of('USD')),
            '1.085',
            $date,
            $date,
        );
    }
}
