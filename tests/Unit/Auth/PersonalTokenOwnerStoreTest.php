<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Application\Service\Credential\RevokeDeletedAccountTokensListener;
use Semitexa\Api\Application\Service\Credential\RevokeResetAccountTokensListener;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/**
 * An account's tokens are listed for it alone, and a deleted account's tokens are revoked
 * with it, nobody else's (tk-osbase-mcp-acts-as-member).
 */
final class PersonalTokenOwnerStoreTest extends TestCase
{
    private OrmManager $orm;
    private MachineCredentialRepository $store;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE api_machine_credentials (
                id BLOB PRIMARY KEY, client_name VARCHAR(255) NOT NULL, secret_hash TEXT NOT NULL,
                scopes_json TEXT NOT NULL, tenant_id VARCHAR(64) NULL, created_at DATETIME NOT NULL,
                last_used_at DATETIME NULL, request_count INT NOT NULL DEFAULT 0, rotated_at DATETIME NULL,
                revoked_at DATETIME NULL, expires_at DATETIME NULL, owner_user_id VARCHAR(64) NULL,
                first_used_at DATETIME NULL
            )',
        );
        $this->store = new MachineCredentialRepository();
        (new \ReflectionProperty($this->store, 'orm'))->setValue($this->store, $this->orm);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function an_account_s_tokens_are_listed_for_it_alone_and_revoked_when_it_is_deleted(): void
    {
        $older = $this->token('alice', '-2 days');
        $newer = $this->token('alice', '-1 day');
        $bobs = $this->token('bob', '-1 day');
        $service = $this->token(null, '-1 day');

        self::assertSame([$newer, $older], array_map(static fn (MachineCredential $c): string => $c->getId(), $this->store->findOwnedBy('alice')));
        self::assertSame([], $this->store->findOwnedBy(''));

        $listener = new RevokeDeletedAccountTokensListener();
        (new \ReflectionProperty($listener, 'credentials'))->setValue($listener, $this->store);
        $listener->handle(new UserDeleted('alice', 'museum'));

        self::assertTrue($this->store->findById($older)?->isRevoked());
        self::assertTrue($this->store->findById($newer)?->isRevoked());
        self::assertFalse($this->store->findById($bobs)?->isRevoked());
        self::assertFalse($this->store->findById($service)?->isRevoked());
        // Nothing left to revoke the second time.
        self::assertSame(0, $this->store->revokeAllOwnedBy('alice', new \DateTimeImmutable()));
        self::assertSame(0, $this->store->revokeAllOwnedBy('', new \DateTimeImmutable()));
    }

    #[Test]
    public function a_reset_password_revokes_the_account_s_tokens_each_reported_and_nobody_else_s(): void
    {
        $live = $this->token('alice', '-2 days');
        $gone = $this->token('alice', '-1 day');
        $bobs = $this->token('bob', '-1 day');
        $this->store->update($this->store->findById($gone)?->revoke(new \DateTimeImmutable('-1 hour')) ?? throw new \LogicException('no token'));

        $events = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $sent = [];
            /** @param array<string, mixed> $payload */
            public function create(string $eventClass, array $payload): object
            {
                return new $eventClass();
            }
            public function dispatch(object $event): void
            {
                $this->sent[] = $event;
            }
            public function addPostDispatchHook(callable $hook): void {}
        };
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $this->store);
        (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events);
        $listener = new RevokeResetAccountTokensListener();
        (new \ReflectionProperty($listener, 'credentials'))->setValue($listener, $this->store);
        (new \ReflectionProperty($listener, 'issuer'))->setValue($listener, $issuer);

        // Its store is missing here: the failure is told, and the tokens are ended all the same (review, api#57).
        (new \ReflectionProperty($listener, 'oauth'))->setValue($listener, new OAuthTokens());

        try {
            $listener->handle(new UserPasswordReset('alice', 'museum'));
            $told = false;
        } catch (\Error) {
            $told = true;
        }
        self::assertTrue($told);

        self::assertTrue($this->store->findById($live)?->isRevoked());
        self::assertFalse($this->store->findById($bobs)?->isRevoked());
        // One report for the token the reset ended; the one revoked before is not reported again.
        self::assertSame([$live], array_map(
            static fn (object $e): string => $e instanceof MachineCredentialRevoked ? $e->getCredentialId() : $e::class,
            $events->sent,
        ));
    }

    #[Test]
    public function a_reset_password_ends_the_tokens_even_when_they_cannot_be_listed(): void
    {
        $tokens = [$this->token('alice', '-2 days'), $this->token('alice', '-1 day')];
        $bobs = $this->token('bob', '-1 day');
        $store = $this->ownerStore();
        $store->method('findOwnedBy')->willThrowException(new \RuntimeException('Deadlock found'));
        $store->method('revokeAllOwnedBy')->willReturnCallback($this->store->revokeAllOwnedBy(...));

        self::assertSame('Deadlock found', $this->reset($store, $this->createStub(EventDispatcherInterface::class)));
        self::assertSame([true, true, false], array_map(fn (string $id): ?bool => $this->store->findById($id)?->isRevoked(), [...$tokens, $bobs]));
    }

    #[Test]
    public function tokens_that_could_not_be_ended_are_not_reported_as_ended(): void
    {
        $this->token('alice', '-1 day');
        $store = $this->ownerStore();
        $store->method('findOwnedBy')->willReturnCallback($this->store->findOwnedBy(...));
        $store->method('revokeAllOwnedBy')->willThrowException(new \RuntimeException('Deadlock found'));
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');

        self::assertSame('Deadlock found', $this->reset($store, $events));
    }

    private function ownerStore(): MachineCredentialRepositoryInterface&MachineCredentialOwnerStoreInterface&Stub
    {
        return $this->createStubForIntersectionOfInterfaces([MachineCredentialRepositoryInterface::class, MachineCredentialOwnerStoreInterface::class]);
    }

    /** Alice's password is reset over $store; what the reset is told of. */
    private function reset(MachineCredentialRepositoryInterface $store, EventDispatcherInterface $events): ?string
    {
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $store);
        (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events);
        $listener = new RevokeResetAccountTokensListener();
        (new \ReflectionProperty($listener, 'credentials'))->setValue($listener, $store);
        (new \ReflectionProperty($listener, 'issuer'))->setValue($listener, $issuer);
        try {
            $listener->handle(new UserPasswordReset('alice', 'museum'));

            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private function token(?string $owner, string $created): string
    {
        $id = Uuid7::generate();
        $this->store->save(new MachineCredential(
            id: $id,
            clientName: 'token ' . $id,
            secretHash: 'h',
            scopes: ['mcp'],
            tenantId: 'museum',
            createdAt: new \DateTimeImmutable($created),
            ownerUserId: $owner,
        ));

        return $id;
    }
}
