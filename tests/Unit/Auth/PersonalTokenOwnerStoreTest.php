<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\AccountTokens;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Application\Service\Credential\RevokeDeletedAccountTokensListener;
use Semitexa\Api\Application\Service\Credential\RevokeDisabledAccountTokensListener;
use Semitexa\Api\Application\Service\Credential\RevokeResetAccountTokensListener;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Event\EventExecution;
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
    #[TestWith([UserPasswordReset::class])]
    #[TestWith([UserDisabled::class])]
    public function a_reset_password_and_a_switched_off_account_revoke_its_tokens_each_reported_and_nobody_else_s(string $event): void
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

        // Its store is missing here: the failure is told, and the tokens are ended all the same (review, api#57).
        try {
            self::tell($event, self::accountTokens($this->store, $events, new OAuthTokens()));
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
    #[TestWith([UserPasswordReset::class])]
    #[TestWith([UserDisabled::class])]
    public function the_tokens_end_even_when_they_cannot_be_listed(string $event): void
    {
        $tokens = [$this->token('alice', '-2 days'), $this->token('alice', '-1 day')];
        $bobs = $this->token('bob', '-1 day');
        $store = $this->ownerStore();
        $store->method('findOwnedBy')->willThrowException(new \RuntimeException('Deadlock found'));
        $store->method('revokeAllOwnedBy')->willReturnCallback($this->store->revokeAllOwnedBy(...));
        $agents = $this->createMock(OAuthGrantRepositoryInterface::class);
        $agents->expects(self::once())->method('revokeAllOf')->with('alice');

        self::assertSame('Deadlock found', $this->toldOf($event, $store, $this->createStub(EventDispatcherInterface::class), $agents));
        self::assertSame([true, true, false], array_map(fn (string $id): ?bool => $this->store->findById($id)?->isRevoked(), [...$tokens, $bobs]));
    }

    /** An operator's own credentials belong to no account. */
    #[Test]
    #[TestWith([UserPasswordReset::class])]
    #[TestWith([UserDisabled::class])]
    public function no_account_means_nobody_s_tokens(string $event): void
    {
        /** @var MachineCredentialRepositoryInterface&MachineCredentialOwnerStoreInterface&MockObject $store */
        $store = $this->createMockForIntersectionOfInterfaces([MachineCredentialRepositoryInterface::class, MachineCredentialOwnerStoreInterface::class]);
        $store->expects(self::never())->method(self::anything());
        $agents = $this->createMock(OAuthGrantRepositoryInterface::class);
        $agents->expects(self::never())->method(self::anything());

        self::assertNull($this->toldOf($event, $store, $this->createStub(EventDispatcherInterface::class), $agents, ''));
    }

    /**
     * At once, not later in a queue: a failure has to reach whoever switches the account off or lets it in.
     *
     * @param class-string $event
     * @param class-string $listener
     */
    #[Test]
    #[TestWith([UserPasswordReset::class, RevokeResetAccountTokensListener::class])]
    #[TestWith([UserDisabled::class, RevokeDisabledAccountTokensListener::class])]
    public function its_event_is_heard_while_it_is_told(string $event, string $listener): void
    {
        $heard = array_map(static fn (\ReflectionAttribute $a): object => $a->newInstance(), (new \ReflectionClass($listener))->getAttributes(AsEventListener::class));

        self::assertEquals([new AsEventListener(event: $event, execution: EventExecution::Sync)], $heard);
    }

    /** Whoever switches the account off, or lets it in again, is told: it then stays off. */
    #[Test]
    #[TestWith([UserPasswordReset::class])]
    #[TestWith([UserDisabled::class])]
    public function tokens_that_could_not_be_ended_are_not_reported_as_ended(string $event): void
    {
        $this->token('alice', '-1 day');
        $store = $this->ownerStore();
        $store->method('findOwnedBy')->willReturnCallback($this->store->findOwnedBy(...));
        $store->method('revokeAllOwnedBy')->willThrowException(new \RuntimeException('Deadlock found'));
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::never())->method('dispatch');

        self::assertSame('Deadlock found', $this->toldOf($event, $store, $events));
    }

    private function ownerStore(): MachineCredentialRepositoryInterface&MachineCredentialOwnerStoreInterface&Stub
    {
        return $this->createStubForIntersectionOfInterfaces([MachineCredentialRepositoryInterface::class, MachineCredentialOwnerStoreInterface::class]);
    }

    /** $event of Alice's over $store; what whoever sent it is told of. */
    private function toldOf(string $event, MachineCredentialRepositoryInterface $store, EventDispatcherInterface $events, ?OAuthGrantRepositoryInterface $agents = null, string $account = 'alice'): ?string
    {
        $oauth = new OAuthTokens();
        (new \ReflectionProperty($oauth, 'codeRows'))->setValue($oauth, $this->createStub(OAuthAuthorizationCodeRepositoryInterface::class));
        (new \ReflectionProperty($oauth, 'grants'))->setValue($oauth, $agents ?? $this->createStub(OAuthGrantRepositoryInterface::class));
        try {
            self::tell($event, self::accountTokens($store, $events, $oauth), $account);

            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private static function accountTokens(MachineCredentialRepositoryInterface $store, EventDispatcherInterface $events, OAuthTokens $oauth): AccountTokens
    {
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $store);
        (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events);
        $tokens = new AccountTokens();
        foreach (['credentials' => $store, 'issuer' => $issuer, 'oauth' => $oauth] as $part => $value) {
            (new \ReflectionProperty($tokens, $part))->setValue($tokens, $value);
        }

        return $tokens;
    }

    private static function tell(string $event, AccountTokens $tokens, string $account = 'alice'): void
    {
        $listener = $event === UserDisabled::class ? new RevokeDisabledAccountTokensListener() : new RevokeResetAccountTokensListener();
        (new \ReflectionProperty($listener, 'tokens'))->setValue($listener, $tokens);
        $listener instanceof RevokeDisabledAccountTokensListener
            ? $listener->handle(new UserDisabled($account, 'museum'))
            : $listener->handle(new UserPasswordReset($account, 'museum'));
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
