<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Security;

use App\Domain\User\Email;
use App\Domain\User\HashedPassword;
use App\Domain\User\User;
use App\Infrastructure\Security\SecurityUser;
use App\Infrastructure\Security\SecurityUserProvider;
use App\Tests\Double\InMemoryUserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class SecurityUserProviderTest extends TestCase
{
    private InMemoryUserRepository $users;
    private SecurityUserProvider $provider;
    private User $alice;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->provider = new SecurityUserProvider($this->users);
        $this->alice = User::register(
            $this->users->nextIdentity(),
            Email::fromString('alice@example.com'),
            HashedPassword::fromString('hash'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );
        $this->users->save($this->alice);
    }

    public function testLoadsUserByEmailIgnoringCase(): void
    {
        $loaded = $this->provider->loadUserByIdentifier(' ALICE@example.com ');

        self::assertSame($this->alice, $loaded->user());
        self::assertSame('alice@example.com', $loaded->getUserIdentifier());
    }

    #[DataProvider('unknownIdentifiers')]
    public function testUnknownOrMalformedEmailIsNotFound(string $identifier): void
    {
        try {
            $this->provider->loadUserByIdentifier($identifier);
            self::fail('Expected UserNotFoundException.');
        } catch (UserNotFoundException $exception) {
            self::assertSame($identifier, $exception->getUserIdentifier());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownIdentifiers(): iterable
    {
        yield 'adresse inconnue' => ['bob@example.com'];
        yield 'adresse mal formée' => ['not-an-email'];
        yield 'vide' => [''];
    }

    public function testRefreshReloadsUserFromRepository(): void
    {
        $refreshed = $this->provider->refreshUser(new SecurityUser($this->alice));

        self::assertSame($this->alice, $refreshed->user());
    }

    public function testRefreshOfDeletedUserIsNotFound(): void
    {
        $ghost = User::register(
            $this->users->nextIdentity(),
            Email::fromString('ghost@example.com'),
            HashedPassword::fromString('hash'),
            new \DateTimeImmutable('2026-12-01 10:00:00', new \DateTimeZone('UTC')),
        );

        $this->expectException(UserNotFoundException::class);

        $this->provider->refreshUser(new SecurityUser($ghost));
    }

    public function testRefreshRejectsForeignUserClass(): void
    {
        $this->expectException(UnsupportedUserException::class);

        $this->provider->refreshUser(new InMemoryUser('alice@example.com', 'hash'));
    }

    public function testSupportsOnlySecurityUser(): void
    {
        self::assertTrue($this->provider->supportsClass(SecurityUser::class));
        self::assertFalse($this->provider->supportsClass(InMemoryUser::class));
    }
}
