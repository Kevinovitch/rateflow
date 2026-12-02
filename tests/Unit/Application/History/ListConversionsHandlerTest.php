<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\History;

use App\Application\History\ConversionHistoryFilter;
use App\Application\History\ConversionHistoryPage;
use App\Application\History\ConversionHistorySlice;
use App\Application\History\ConversionView;
use App\Application\History\InvalidHistoryQuery;
use App\Application\History\ListConversions;
use App\Application\History\ListConversionsHandler;
use App\Application\User\UnknownUser;
use App\Application\User\UserIdResolver;
use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Tests\Double\InMemoryUserRepository;
use App\Tests\Double\SpyConversionHistoryReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListConversionsHandlerTest extends TestCase
{
    private const string EMAIL = 'alice@example.com';
    private const string PARIS = 'Europe/Paris';

    private InMemoryUserRepository $users;
    private User $user;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->user = User::register(
            $this->users->nextIdentity(),
            Email::fromString(self::EMAIL),
            HashedPassword::fromString('secret-hash'),
            new \DateTimeImmutable('2026-11-30 08:00:00', new \DateTimeZone('UTC')),
        );
        $this->users->save($this->user);
    }

    public function testDefaultsToTheFirstPageOfThirtyWithoutFilterForTheAuthenticatedUser(): void
    {
        $view = new ConversionView('019ad6a2-5c1e-7a3b-9f0d-3e2b1c4d5a6f', '100.00', 'EUR', '108.50', 'USD', '1.085', '2026-12-01', '2026-12-02T09:15:42+00:00');
        $reader = new SpyConversionHistoryReader(new ConversionHistorySlice([$view], 31));

        $page = $this->handler($reader)(new ListConversions(self::EMAIL));

        self::assertEquals(new ConversionHistoryPage([$view], 31, 1, 30), $page);
        self::assertCount(1, $reader->reads);
        self::assertSame(0, $reader->reads[0]['offset']);
        self::assertSame(30, $reader->reads[0]['limit']);
        self::assertEquals(new ConversionHistoryFilter($this->user->id()), $reader->reads[0]['filter']);
    }

    public function testPageAndItemsPerPageGiveOffsetAndLimit(): void
    {
        $reader = new SpyConversionHistoryReader(new ConversionHistorySlice([], 25));

        $page = $this->handler($reader)(new ListConversions(self::EMAIL, page: '2', itemsPerPage: '10'));

        self::assertSame(2, $page->page);
        self::assertSame(10, $page->itemsPerPage);
        self::assertSame(25, $page->totalItems);
        self::assertSame(10, $reader->reads[0]['offset']);
        self::assertSame(10, $reader->reads[0]['limit']);
    }

    public function testAcceptsOneToOneHundredItemsPerPage(): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader)(new ListConversions(self::EMAIL, page: '3', itemsPerPage: '100'));
        $this->handler($reader)(new ListConversions(self::EMAIL, itemsPerPage: '1'));

        self::assertSame(200, $reader->reads[0]['offset']);
        self::assertSame(100, $reader->reads[0]['limit']);
        self::assertSame(1, $reader->reads[1]['limit']);
    }

    public function testCurrenciesArePassedAsReceivedWithoutValidation(): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader)(new ListConversions(self::EMAIL, source: 'EUR', target: 'xyz'));

        self::assertSame('EUR', $reader->reads[0]['filter']->source);
        self::assertSame('xyz', $reader->reads[0]['filter']->target);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function parisDays(): iterable
    {
        // from, to, début inclus et fin exclue attendus en UTC
        yield 'novembre (UTC+1)' => ['2026-11-01', '2026-11-15', '2026-10-31T23:00:00+00:00', '2026-11-15T23:00:00+00:00'];
        yield 'juillet (UTC+2)' => ['2026-07-01', '2026-07-31', '2026-06-30T22:00:00+00:00', '2026-07-31T22:00:00+00:00'];
        yield "passage à l'heure d'hiver, jour de 25 h" => ['2026-10-25', '2026-10-25', '2026-10-24T22:00:00+00:00', '2026-10-25T23:00:00+00:00'];
        yield "passage à l'heure d'été, jour de 23 h" => ['2026-03-29', '2026-03-29', '2026-03-28T23:00:00+00:00', '2026-03-29T22:00:00+00:00'];
        yield 'année bissextile' => ['2028-02-29', '2028-02-29', '2028-02-28T23:00:00+00:00', '2028-02-29T23:00:00+00:00'];
    }

    #[DataProvider('parisDays')]
    public function testDaysAreThoseOfParisFromIncludedToIncluded(string $from, string $to, string $expectedFrom, string $expectedBefore): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader)(new ListConversions(self::EMAIL, from: $from, to: $to));

        $filter = $reader->reads[0]['filter'];
        self::assertSame($expectedFrom, $filter->performedFrom?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame($expectedBefore, $filter->performedBefore?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testEachBoundAlone(): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader)(new ListConversions(self::EMAIL, from: '2026-11-01'));
        $this->handler($reader)(new ListConversions(self::EMAIL, to: '2026-11-15'));

        self::assertNotNull($reader->reads[0]['filter']->performedFrom);
        self::assertNull($reader->reads[0]['filter']->performedBefore);
        self::assertNull($reader->reads[1]['filter']->performedFrom);
        self::assertSame('2026-11-15T23:00:00+00:00', $reader->reads[1]['filter']->performedBefore?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testTimeZoneOfTheDaysIsTheConfiguredOne(): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader, 'UTC')(new ListConversions(self::EMAIL, from: '2026-11-01', to: '2026-11-15'));

        self::assertSame('2026-11-01T00:00:00+00:00', $reader->reads[0]['filter']->performedFrom?->format(\DATE_ATOM));
        self::assertSame('2026-11-16T00:00:00+00:00', $reader->reads[0]['filter']->performedBefore?->format(\DATE_ATOM));
    }

    public function testUnknownTimeZoneIsAConfigurationError(): void
    {
        $this->expectException(\Exception::class);

        $this->handler(new SpyConversionHistoryReader(), 'Europe/Atlantis');
    }

    /**
     * @return iterable<string, array{ListConversions, array<string, string>}>
     */
    public static function invalidQueries(): iterable
    {
        $page = 'This value should be a positive integer.';
        $itemsPerPage = 'This value should be an integer between 1 and 100.';
        $date = 'This value should be a valid date in the YYYY-MM-DD format.';

        yield 'page 0' => [new ListConversions(self::EMAIL, page: '0'), ['page' => $page]];
        yield 'page négative' => [new ListConversions(self::EMAIL, page: '-2'), ['page' => $page]];
        yield 'page vide' => [new ListConversions(self::EMAIL, page: ''), ['page' => $page]];
        yield 'page décimale' => [new ListConversions(self::EMAIL, page: '1.5'), ['page' => $page]];
        yield 'page avec signe' => [new ListConversions(self::EMAIL, page: '+2'), ['page' => $page]];
        yield 'page avec blancs' => [new ListConversions(self::EMAIL, page: ' 2'), ['page' => $page]];
        yield 'page démesurée' => [new ListConversions(self::EMAIL, page: '99999999999999999999'), ['page' => $page]];
        yield 'itemsPerPage 0' => [new ListConversions(self::EMAIL, itemsPerPage: '0'), ['itemsPerPage' => $itemsPerPage]];
        yield 'itemsPerPage 101' => [new ListConversions(self::EMAIL, itemsPerPage: '101'), ['itemsPerPage' => $itemsPerPage]];
        yield 'itemsPerPage non entier' => [new ListConversions(self::EMAIL, itemsPerPage: 'dix'), ['itemsPerPage' => $itemsPerPage]];
        yield 'jour inexistant' => [new ListConversions(self::EMAIL, from: '2026-02-29'), ['from' => $date]];
        yield 'mois inexistant' => [new ListConversions(self::EMAIL, to: '2026-13-01'), ['to' => $date]];
        yield 'format français' => [new ListConversions(self::EMAIL, from: '01/11/2026'), ['from' => $date]];
        yield 'date et heure' => [new ListConversions(self::EMAIL, to: '2026-11-15T10:00:00'), ['to' => $date]];
        yield 'chiffres manquants' => [new ListConversions(self::EMAIL, from: '2026-11-1'), ['from' => $date]];
        yield 'from après to' => [new ListConversions(self::EMAIL, from: '2026-11-16', to: '2026-11-15'), ['to' => 'This value should be on or after "from" (2026-11-16).']];
        yield 'tout à la fois' => [
            new ListConversions(self::EMAIL, page: '0', itemsPerPage: '101', from: 'hier', to: 'demain'),
            ['page' => $page, 'itemsPerPage' => $itemsPerPage, 'from' => $date, 'to' => $date],
        ];
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('invalidQueries')]
    public function testRefusesEachInvalidParameterWithoutReading(ListConversions $query, array $expected): void
    {
        $reader = new SpyConversionHistoryReader();

        try {
            $this->handler($reader)($query);
            self::fail('The query should be refused.');
        } catch (InvalidHistoryQuery $exception) {
            self::assertSame($expected, $exception->errors());
        }

        self::assertSame([], $reader->reads);
    }

    public function testSameDayForFromAndToIsAccepted(): void
    {
        $reader = new SpyConversionHistoryReader();

        $this->handler($reader)(new ListConversions(self::EMAIL, from: '2026-11-15', to: '2026-11-15'));

        self::assertCount(1, $reader->reads);
    }

    public function testUnknownUserIsRefusedBeforeAnyRead(): void
    {
        $reader = new SpyConversionHistoryReader();

        try {
            $this->handler($reader)(new ListConversions('bob@example.com'));
            self::fail('An unknown user should be refused.');
        } catch (UnknownUser $exception) {
            self::assertSame('No user has the email address "bob@example.com".', $exception->getMessage());
        }

        self::assertSame([], $reader->reads);
    }

    private function handler(SpyConversionHistoryReader $reader, string $timezone = self::PARIS): ListConversionsHandler
    {
        return new ListConversionsHandler($reader, new UserIdResolver($this->users), $timezone);
    }
}
