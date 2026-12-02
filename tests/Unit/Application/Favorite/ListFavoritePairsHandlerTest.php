<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Favorite;

use App\Application\Favorite\FavoritePairView;
use App\Application\Favorite\ListFavoritePairs;
use App\Application\Favorite\ListFavoritePairsHandler;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Money\Currency;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Tests\Double\InMemoryFavoritePairRepository;
use App\Tests\Double\InMemoryUserRepository;
use PHPUnit\Framework\TestCase;

final class ListFavoritePairsHandlerTest extends TestCase
{
    private InMemoryFavoritePairRepository $favorites;
    private InMemoryUserRepository $users;
    private ListFavoritePairsHandler $handler;

    protected function setUp(): void
    {
        $this->favorites = new InMemoryFavoritePairRepository();
        $this->users = new InMemoryUserRepository();
        $this->handler = new ListFavoritePairsHandler($this->favorites, new UserIdResolver($this->users));
    }

    public function testListsOnlyThePairsOfTheAuthenticatedUserSorted(): void
    {
        $alice = $this->register('alice@example.com');
        $bob = $this->register('bob@example.com');
        $this->add($alice, 'USD', 'EUR');
        $this->add($bob, 'GBP', 'JPY');
        $this->add($alice, 'EUR', 'USD');

        $views = ($this->handler)(new ListFavoritePairs('alice@example.com'));

        self::assertEquals([new FavoritePairView('EUR', 'USD'), new FavoritePairView('USD', 'EUR')], $views);
    }

    public function testIsEmptyWithoutFavorites(): void
    {
        $this->register('alice@example.com');

        self::assertSame([], ($this->handler)(new ListFavoritePairs('alice@example.com')));
    }

    public function testRejectsAnUnknownUser(): void
    {
        $this->expectException(UnknownUser::class);

        ($this->handler)(new ListFavoritePairs('ghost@example.com'));
    }

    private function add(UserId $userId, string $source, string $target): void
    {
        $this->favorites->add(FavoritePair::add($this->favorites->nextIdentity(), $userId, Currency::of($source), Currency::of($target)));
    }

    private function register(string $email): UserId
    {
        $user = User::register(
            $this->users->nextIdentity(),
            Email::fromString($email),
            HashedPassword::fromString('hash'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
        $this->users->save($user);

        return $user->id();
    }
}
