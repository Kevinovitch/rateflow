<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use App\Domain\Favorite\Exception\FavoritePairAlreadyAdded;
use App\Domain\Favorite\FavoritePair;
use App\Domain\Favorite\FavoritePairRepository;
use App\Domain\Money\Currency;
use App\Domain\User\UserId;
use PHPUnit\Framework\TestCase;

/**
 * Comportement attendu de tout adaptateur de FavoritePairRepository (en mémoire, Doctrine...).
 *
 * Chaque adaptateur l'étend et ne fournit que createRepository(), qui renvoie un dépôt vide.
 */
abstract class FavoritePairRepositoryContractTest extends TestCase
{
    protected const string ALICE = '0b8f5a5e-6f0e-4d52-9a3c-2f1d6c7e8a91';
    protected const string BOB = '5c2e9d14-3b7a-4f86-8e21-9d0c4b6a1f37';

    abstract protected function createRepository(): FavoritePairRepository;

    public function testListsAddedPairsOfTheUser(): void
    {
        $repository = $this->createRepository();
        $pair = $this->pair($repository, self::ALICE, 'EUR', 'USD');

        $repository->add($pair);

        $pairs = $repository->ofUser(UserId::fromString(self::ALICE));
        self::assertCount(1, $pairs);
        self::assertTrue($pair->id()->equals($pairs[0]->id()));
        self::assertTrue($pairs[0]->isSamePairAs($pair));
    }

    public function testListIsEmptyForAUserWithoutFavorites(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));

        self::assertSame([], $repository->ofUser(UserId::fromString(self::BOB)));
    }

    public function testListsOnlyThePairsOfTheGivenUser(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
        $repository->add($this->pair($repository, self::BOB, 'GBP', 'JPY'));

        self::assertSame([['EUR', 'USD']], self::codes($repository->ofUser(UserId::fromString(self::ALICE))));
        self::assertSame([['GBP', 'JPY']], self::codes($repository->ofUser(UserId::fromString(self::BOB))));
    }

    public function testSortsPairsBySourceThenTarget(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'USD', 'EUR'));
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'JPY'));

        self::assertSame(
            [['EUR', 'JPY'], ['EUR', 'USD'], ['USD', 'EUR']],
            self::codes($repository->ofUser(UserId::fromString(self::ALICE))),
        );
    }

    public function testRejectsTheSamePairForTheSameUser(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));

        try {
            $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
            self::fail('Expected FavoritePairAlreadyAdded.');
        } catch (FavoritePairAlreadyAdded $exception) {
            self::assertSame('The pair EUR → USD is already in your favorites.', $exception->getMessage());
        }

        self::assertCount(1, $repository->ofUser(UserId::fromString(self::ALICE)));
    }

    public function testAcceptsTheSamePairForAnotherUserAndTheReversePair(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));

        $repository->add($this->pair($repository, self::BOB, 'EUR', 'USD'));
        $repository->add($this->pair($repository, self::ALICE, 'USD', 'EUR'));

        self::assertSame([['EUR', 'USD'], ['USD', 'EUR']], self::codes($repository->ofUser(UserId::fromString(self::ALICE))));
        self::assertSame([['EUR', 'USD']], self::codes($repository->ofUser(UserId::fromString(self::BOB))));
    }

    public function testRemainsUsableAfterRejectingAPair(): void
    {
        $repository = $this->createRepository();
        $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));

        try {
            $repository->add($this->pair($repository, self::ALICE, 'EUR', 'USD'));
        } catch (FavoritePairAlreadyAdded) {
        }

        $repository->add($this->pair($repository, self::ALICE, 'GBP', 'USD'));

        self::assertSame([['EUR', 'USD'], ['GBP', 'USD']], self::codes($repository->ofUser(UserId::fromString(self::ALICE))));
    }

    public function testNextIdentityIsUnique(): void
    {
        $repository = $this->createRepository();

        $ids = [];
        for ($i = 0; $i < 100; ++$i) {
            $ids[] = $repository->nextIdentity()->toString();
        }

        self::assertCount(100, array_unique($ids));
    }

    protected function pair(FavoritePairRepository $repository, string $userId, string $source, string $target): FavoritePair
    {
        return FavoritePair::add($repository->nextIdentity(), UserId::fromString($userId), Currency::of($source), Currency::of($target));
    }

    /**
     * @param list<FavoritePair> $pairs
     *
     * @return list<array{string, string}>
     */
    private static function codes(array $pairs): array
    {
        return array_map(static fn(FavoritePair $pair): array => [$pair->source()->code(), $pair->target()->code()], $pairs);
    }
}
