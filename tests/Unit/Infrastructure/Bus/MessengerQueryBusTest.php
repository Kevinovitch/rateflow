<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Bus;

use App\Application\Currency\CurrencyView;
use App\Application\Currency\ListCurrencies;
use App\Application\Currency\ListCurrenciesHandler;
use App\Domain\Money\Currency;
use App\Domain\Money\Exception\CurrencyCatalogUnavailable;
use App\Domain\Money\NamedCurrency;
use App\Infrastructure\Bus\MessengerQueryBus;
use App\Tests\Double\InMemoryCurrencyCatalog;
use App\Tests\Double\SpyCurrencyCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * Bus Messenger réel (middleware handle_message), sans conteneur.
 */
final class MessengerQueryBusTest extends TestCase
{
    public function testReturnsTheResultOfTheHandler(): void
    {
        $bus = self::busWith(new ListCurrenciesHandler(new InMemoryCurrencyCatalog(NamedCurrency::of(Currency::of('EUR'), 'Euro'))));

        self::assertEquals([new CurrencyView('EUR', 'Euro')], $bus->ask(new ListCurrencies()));
    }

    public function testRethrowsTheHandlerExceptionUnwrapped(): void
    {
        $failure = CurrencyCatalogUnavailable::because();
        $catalog = new SpyCurrencyCatalog();
        $catalog->failWith($failure);
        $bus = self::busWith(new ListCurrenciesHandler($catalog));

        $this->expectExceptionObject($failure);

        $bus->ask(new ListCurrencies());
    }

    public function testRefusesAQueryWithoutHandler(): void
    {
        $bus = new MessengerQueryBus(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([]), allowNoHandlers: true)]));

        $this->expectException(LogicException::class);

        $bus->ask(new ListCurrencies());
    }

    private static function busWith(ListCurrenciesHandler $handler): MessengerQueryBus
    {
        return new MessengerQueryBus(new MessageBus([
            new HandleMessageMiddleware(new HandlersLocator([ListCurrencies::class => [$handler]])),
        ]));
    }
}
