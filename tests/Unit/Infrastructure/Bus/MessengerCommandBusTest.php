<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Bus;

use App\Application\Conversion\ConversionResult;
use App\Application\Conversion\ConvertCurrencyCommand;
use App\Application\Conversion\ConvertCurrencyHandler;
use App\Application\Conversion\InvalidConversionInput;
use App\Application\User\UserIdResolver;
use App\Domain\Money\Currency;
use App\Domain\Money\NamedCurrency;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Infrastructure\Bus\MessengerCommandBus;
use App\Tests\Double\FrozenClock;
use App\Tests\Double\InMemoryCurrencyCatalog;
use App\Tests\Double\InMemoryExchangeRateProvider;
use App\Tests\Double\InMemoryUserRepository;
use App\Tests\Double\RecordingEventBus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * Bus Messenger réel (middleware handle_message), sans conteneur.
 */
final class MessengerCommandBusTest extends TestCase
{
    public function testReturnsTheResultOfTheHandler(): void
    {
        $bus = self::busWith(self::handler());

        self::assertEquals(
            new ConversionResult('100.00', 'EUR', '1', '2026-12-02', 'EUR', 'EUR'),
            $bus->dispatch(new ConvertCurrencyCommand('alice@example.com', '100', 'EUR', 'EUR')),
        );
    }

    public function testRethrowsTheHandlerExceptionUnwrapped(): void
    {
        $bus = self::busWith(self::handler());

        $this->expectException(InvalidConversionInput::class);
        $this->expectExceptionMessage('amount: This value should be strictly positive.');

        $bus->dispatch(new ConvertCurrencyCommand('alice@example.com', '-5', 'EUR', 'EUR'));
    }

    public function testRefusesACommandWithoutHandler(): void
    {
        $bus = new MessengerCommandBus(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([]), allowNoHandlers: true)]));

        $this->expectException(LogicException::class);

        $bus->dispatch(new ConvertCurrencyCommand('alice@example.com', '100', 'EUR', 'EUR'));
    }

    private static function busWith(ConvertCurrencyHandler $handler): MessengerCommandBus
    {
        return new MessengerCommandBus(new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([ConvertCurrencyCommand::class => [$handler]])),
        ]));
    }

    private static function handler(): ConvertCurrencyHandler
    {
        $users = new InMemoryUserRepository();
        $users->save(User::register(
            $users->nextIdentity(),
            Email::fromString('alice@example.com'),
            HashedPassword::fromString('secret-hash'),
            new \DateTimeImmutable('2026-11-30 08:00:00', new \DateTimeZone('UTC')),
        ));

        return new ConvertCurrencyHandler(
            new UserIdResolver($users),
            new InMemoryCurrencyCatalog(NamedCurrency::of(Currency::of('EUR'), 'Euro')),
            new InMemoryExchangeRateProvider(),
            new RecordingEventBus(),
            new FrozenClock(new \DateTimeImmutable('2026-12-02 09:15:00', new \DateTimeZone('UTC'))),
        );
    }
}
