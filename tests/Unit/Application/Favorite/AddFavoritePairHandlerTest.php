<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Favorite;

use App\Application\Favorite\AddFavoritePairCommand;
use App\Application\Favorite\AddFavoritePairHandler;
use App\Application\Favorite\InvalidFavoritePairInput;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Domain\User\UserId;
use App\Tests\Double\InMemoryFavoritePairRepository;
use App\Tests\Double\InMemoryUserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddFavoritePairHandlerTest extends TestCase
{
    private const string ALICE = 'alice@example.com';
    private const string BOB = 'bob@example.com';

    private InMemoryFavoritePairRepository $favorites;
    private InMemoryUserRepository $users;
    private AddFavoritePairHandler $handler;

    protected function setUp(): void
    {
        $this->favorites = new InMemoryFavoritePairRepository();
        $this->users = new InMemoryUserRepository();
        $this->handler = new AddFavoritePairHandler($this->favorites, new UserIdResolver($this->users));
    }

    public function testAddsThePairToTheFavoritesOfTheUser(): void
    {
        $alice = $this->register(self::ALICE);

        $view = ($this->handler)(new AddFavoritePairCommand(self::ALICE, 'EUR', 'USD'));

        self::assertSame('EUR', $view->source);
        self::assertSame('USD', $view->target);
        $pairs = $this->favorites->ofUser($alice);
        self::assertCount(1, $pairs);
        self::assertSame(['EUR', 'USD'], [$pairs[0]->source()->code(), $pairs[0]->target()->code()]);
    }

    public function testRejectsAPairAlreadyInTheFavoritesOfTheUser(): void
    {
        $alice = $this->register(self::ALICE);
        ($this->handler)(new AddFavoritePairCommand(self::ALICE, 'EUR', 'USD'));

        try {
            ($this->handler)(new AddFavoritePairCommand(self::ALICE, 'EUR', 'USD'));
            self::fail('Expected FavoritePairAlreadyAdded.');
        } catch (FavoritePairAlreadyAdded $exception) {
            self::assertSame('The pair EUR → USD is already in your favorites.', $exception->getMessage());
        }

        self::assertCount(1, $this->favorites->ofUser($alice));
    }

    public function testAcceptsThePairOfAnotherUser(): void
    {
        $this->register(self::ALICE);
        $bob = $this->register(self::BOB);
        ($this->handler)(new AddFavoritePairCommand(self::ALICE, 'EUR', 'USD'));

        ($this->handler)(new AddFavoritePairCommand(self::BOB, 'EUR', 'USD'));

        self::assertCount(1, $this->favorites->ofUser($bob));
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function invalidPairs(): iterable
    {
        $notIso = '"%s" is not a current ISO 4217 currency code (three uppercase letters, e.g. "EUR").';

        yield 'source inconnue' => ['ABC', 'USD', ['source' => sprintf($notIso, 'ABC')]];
        yield 'cible en minuscules' => ['EUR', 'usd', ['target' => sprintf($notIso, 'usd')]];
        yield 'devise retirée' => ['FRF', 'USD', ['source' => sprintf($notIso, 'FRF')]];
        yield 'deux codes refusés' => ['', 'US', ['source' => sprintf($notIso, ''), 'target' => sprintf($notIso, 'US')]];
        yield 'même devise' => ['EUR', 'EUR', ['target' => 'This value should be different from "source" (EUR).']];
    }

    /**
     * @param array<string, string> $errors
     */
    #[DataProvider('invalidPairs')]
    public function testRejectsEachInvalidFieldWithoutAddingAnything(string $source, string $target, array $errors): void
    {
        $alice = $this->register(self::ALICE);

        try {
            ($this->handler)(new AddFavoritePairCommand(self::ALICE, $source, $target));
            self::fail('Expected InvalidFavoritePairInput.');
        } catch (InvalidFavoritePairInput $exception) {
            self::assertSame($errors, $exception->errors());
            self::assertSame(
                implode("\n", array_map(static fn(string $field, string $message): string => $field . ': ' . $message, array_keys($errors), $errors)),
                $exception->getMessage(),
            );
        }

        self::assertSame([], $this->favorites->ofUser($alice));
    }

    public function testRejectsAnUnknownUser(): void
    {
        $this->expectException(UnknownUser::class);

        ($this->handler)(new AddFavoritePairCommand('ghost@example.com', 'EUR', 'USD'));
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
