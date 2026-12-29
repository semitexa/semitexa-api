<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Auth\MachineAuthHandler;
use Semitexa\Api\Auth\TokenAccount;
use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Api\Domain\Contract\TokenAccountAccessInterface;
use Semitexa\Api\Domain\Contract\ActAccessInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialFirstUseClaimInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Pipeline\RequiresScopeListener;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Auth\Event\MachineCredentialFirstUsed;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Exception\AccessDeniedException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * A personal access token acts as one account on one site, holds only `mcp`, and stops
 * the moment its account cannot act: disabled, deleted, or of another site.
 */
final class PersonalAccessTokenTest extends TestCase
{
    private const string ACT = '0123456789abcdef0123456789abcdef';

    #[Test]
    public function a_token_is_its_account_on_its_site_and_holds_only_mcp(): void
    {
        [$store, $issuer, $events] = $this->issuer();
        $issued = $issuer->issueForAccount('alice', 'museum', 'claude desktop');

        self::assertSame(['mcp'], $issued->credential->getScopes());
        self::assertSame('alice', $issued->credential->getOwnerUserId());
        self::assertSame('museum', $issued->credential->getTenantId());
        self::assertInstanceOf(MachineCredentialIssued::class, $events->seen[0] ?? null);
        self::assertSame(['alice', 'museum'], [$events->seen[0]->getAccountId(), $events->seen[0]->getTenantId()]);

        $result = $this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], $events);
        self::assertTrue($result?->success);
        $principal = $result->user;
        self::assertInstanceOf(MachinePrincipal::class, $principal);
        self::assertSame('alice', $principal->actingAccountId());
        self::assertInstanceOf(MachineCredentialFirstUsed::class, $events->seen[1] ?? null);

        // Its first use is journaled once.
        self::assertTrue($this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], $events)?->success);
        self::assertCount(2, $events->seen);
    }

    #[Test]
    public function a_token_needs_an_account_a_site_and_a_name(): void
    {
        [, $issuer] = $this->issuer();
        foreach ([['', 'museum', 'x'], ['alice', ' ', 'x'], ['alice', 'museum', '']] as [$owner, $site, $name]) {
            try {
                $issuer->issueForAccount($owner, $site, $name);
                self::fail("issued for '{$owner}' on '{$site}' named '{$name}'");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function a_token_stops_when_its_account_cannot_act(): void
    {
        [$store, $issuer] = $this->issuer();
        $token = $issuer->issueForAccount('alice', 'museum', 'claude desktop')->token;

        // Disabled or deleted: the provider finds nobody.
        self::assertFalse($this->authenticate($store, $token, 'museum', [])?->success);
        // An account of another site, under the same id.
        self::assertFalse($this->authenticate($store, $token, 'museum', ['alice' => new PatAccount('alice', 'library')])?->success);
        // An account that does not say its site.
        self::assertFalse($this->authenticate($store, $token, 'museum', ['alice' => new PatAccountWithoutSite('alice')])?->success);
        // No user provider at all.
        self::assertFalse($this->authenticate($store, $token, 'museum', null)?->success);
        // Bound to its site like any credential.
        self::assertFalse($this->authenticate($store, $token, 'library', ['alice' => new PatAccount('alice', 'museum')])?->success);
    }

    /** An application with a customer sign-in of its own binds its own provider, and that one knows none of the console's accounts. */
    #[Test]
    public function whoever_keeps_the_account_decides_before_the_applications_own_provider(): void
    {
        [$store, $issuer] = $this->issuer();
        $token = $issuer->issueForAccount('alice', 'museum', 'claude desktop')->token;
        $said = $asked = [];
        foreach ([
            'kept, and the provider knows nobody' => [true, []],
            'kept, and there is no provider' => [true, null],
            'kept and switched off, whatever the provider says' => [false, ['alice' => new PatAccount('alice', 'museum')]],
            'not kept, the provider knows it' => [null, ['alice' => new PatAccount('alice', 'museum')]],
            'not kept, the provider has it on another site' => [null, ['alice' => new PatAccount('alice', 'library')]],
            'not kept, and the provider knows nobody' => [null, []],
            'not kept, and there is no provider' => [null, null],
        ] as $case => [$may, $accounts]) {
            $kept = new PatKeptAccounts($may);
            $said[$case] = $this->authenticate($store, $token, 'museum', $accounts, kept: $kept)?->success;
            $asked[] = $kept->asked;
        }

        self::assertSame([true, true, false, true, false, false, false], array_values($said));
        self::assertSame(array_fill(0, 7, [['alice', 'museum']]), $asked, 'about this account at the site the token is for, once');
    }

    /** A reset that nobody could be told of has revoked nothing; whoever keeps the account still knows when it was. */
    #[Test]
    public function a_token_from_before_its_account_ended_them_all_acts_no_more(): void
    {
        [$store, $issuer] = $this->issuer();
        $issued = $issuer->issueForAccount('alice', 'museum', 'claude desktop');
        $madeAt = $store->findById(strstr($issued->token, ':', true) ?: '')?->getCreatedAt();
        self::assertNotNull($madeAt);
        $keptSince = static fn (\DateTimeImmutable $from): TokenAccountAccessInterface => new class ($from) implements TokenAccountAccessInterface {
            public function __construct(private readonly \DateTimeImmutable $from) {}
            public function mayAct(string $accountId, string $tenantId): bool { return [$accountId, $tenantId] === ['alice', 'museum']; }
            public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): bool { return [$accountId, $tenantId] === ['alice', 'museum'] && $madeAt >= $this->from; }
        };

        self::assertTrue($this->authenticate($store, $issued->token, 'museum', null, kept: $keptSince($madeAt))?->success);

        // Nobody who has not shown the token itself, at its own site, ends it.
        $id = strstr($issued->token, ':', true) ?: '';
        $later = $keptSince($madeAt->modify('+1 second'));
        self::assertFalse($this->authenticate($store, $id . ':guessed', 'museum', null, kept: $later)?->success);
        self::assertFalse($this->authenticate($store, $issued->token, 'library', null, kept: $later)?->success);
        self::assertFalse($store->findById($id)?->isRevoked());

        // Refused also where it cannot be written down that it has ended.
        $store->isReadOnly = true;
        self::assertSame('The account of this personal access token cannot act here.', $this->authenticate($store, $issued->token, 'museum', null, kept: $later)?->reason);
        self::assertFalse($store->findById($id)?->isRevoked());
        $store->isReadOnly = false;

        $refused = $this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], kept: $keptSince($madeAt->modify('+1 second')));
        self::assertFalse($refused?->success, 'whatever the provider of the application says');
        self::assertSame('The account of this personal access token cannot act here.', $refused->reason);

        // It is off the account's list as well, and ended for good: the account never takes it back.
        self::assertSame('Machine credential has been revoked.', $this->authenticate($store, $issued->token, 'museum', null, kept: $keptSince($madeAt))?->reason);
        $other = $issuer->issueForAccount('alice', 'museum', 'a script');
        $off = new class implements TokenAccountAccessInterface {
            public function mayAct(string $accountId, string $tenantId): bool { return false; }
            public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): bool { return false; }
        };
        self::assertFalse($this->authenticate($store, $other->token, 'museum', null, kept: $off)?->success);
        self::assertTrue($this->authenticate($store, $other->token, 'museum', null, kept: $keptSince($madeAt))?->success, 'an account that cannot act now ends nothing by it');
    }

    /** Whoever keeps the account looks it up in the database for each question. */
    #[Test]
    public function the_age_of_a_token_is_asked_once(): void
    {
        $kept = new class implements TokenAccountAccessInterface {
            /** @var list<string> */
            public array $asked = [];
            public function mayAct(string $accountId, string $tenantId): bool { $this->asked[] = 'account'; return true; }
            public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): bool { $this->asked[] = 'token'; return $madeAt->getTimestamp() > 0; }
        };
        $ended = 0;
        $end = static function () use (&$ended): void { $ended++; };

        self::assertNull(TokenAccount::refusal($kept, null, 'alice', 'museum', new \DateTimeImmutable('@1'), $end, 't-1'));
        self::assertSame([['token'], 0], [$kept->asked, $ended]);
        self::assertNotNull(TokenAccount::refusal($kept, null, 'alice', 'museum', new \DateTimeImmutable('@0'), $end, 't-1'));
        self::assertSame([['token', 'token', 'account'], 1], [$kept->asked, $ended]);
    }

    /** The other tests here set it by hand. Left out by the container, a token would be refused for ever and stay on the list. */
    #[Test]
    public function the_container_gives_the_handler_what_ends_a_token(): void
    {
        self::assertCount(1, (new \ReflectionProperty(MachineAuthHandler::class, 'issuer'))->getAttributes(InjectAsReadonly::class));
    }

    #[Test]
    public function an_account_revokes_only_its_own_tokens_and_none_is_rotated(): void
    {
        [$store, $issuer, $events] = $this->issuer();
        $id = $issuer->issueForAccount('alice', 'museum', 'claude desktop')->credential->getId();

        self::assertNull($issuer->revokeForAccount($id, 'bob'));
        self::assertNull($issuer->revokeForAccount($id, ''));
        self::assertFalse($store->findById($id)?->isRevoked());

        $revoked = $issuer->revokeForAccount($id, 'alice');
        self::assertTrue($revoked?->isRevoked());
        self::assertInstanceOf(MachineCredentialRevoked::class, $events->seen[1] ?? null);
        // Revoking again reports it again: a report lost after the revoke has a way back.
        self::assertTrue($issuer->revokeForAccount($id, 'alice')?->isRevoked());
        self::assertInstanceOf(MachineCredentialRevoked::class, $events->seen[2] ?? null);

        $this->expectException(\InvalidArgumentException::class);
        $issuer->rotate(new MachineCredential(id: 'c', clientName: 'n', secretHash: 'h', scopes: ['mcp'], tenantId: 'museum', ownerUserId: 'alice'));
    }

    /** Only routes that name its scope: elsewhere it would act as its account beyond `mcp` (Fable). */
    #[Test]
    public function a_token_reaches_only_routes_that_require_its_scope(): void
    {
        $listener = new RequiresScopeListener();
        $owned = new MachinePrincipal(new MachineCredential(id: 'c', clientName: 'n', secretHash: 'h', scopes: ['mcp'], tenantId: 'museum', ownerUserId: 'alice'));
        $service = new MachinePrincipal(new MachineCredential(id: 'd', clientName: 'erp', secretHash: 'h', scopes: []));

        $listener->handle($this->context(new PatMcpPayload(), $owned));
        $listener->handle($this->context(new PatOpenPayload(), $service));
        $this->addToAssertionCount(2);

        $this->expectException(AccessDeniedException::class);
        $listener->handle($this->context(new PatOpenPayload(), $owned));
    }

    private function context(object $payload, MachinePrincipal $principal): RequestPipelineContext
    {
        $context = new RequestPipelineContext(
            requestDto: $payload,
            route: (new \ReflectionClass(DiscoveredRoute::class))->newInstanceWithoutConstructor(),
            request: new Request('POST', '/mcp', [], [], [], [], []),
        );
        $context->authResult = AuthResult::successAsService($principal);

        return $context;
    }

    /** A release before owners reads the row as a service credential: its hash must not verify there (review, api#48). */
    #[Test]
    public function an_older_reader_cannot_verify_a_personal_token_and_an_owner_needs_the_mark(): void
    {
        [$store, $issuer] = $this->issuer();
        $issued = $issuer->issueForAccount('alice', 'museum', 'claude desktop');
        $secret = substr($issued->token, strlen($issued->credential->getId()) + 1);
        $stored = $issued->credential->getSecretHash();

        self::assertStringStartsWith(MachineCredential::ACCOUNT_HASH_MARK, $stored);
        self::assertFalse(password_verify($secret, $stored), 'what the old verifySecret() does');
        self::assertTrue($issued->credential->verifySecret($secret));
        // An owner written onto a service row, or the mark without an owner, verifies nothing.
        $plain = password_hash('s3cret', PASSWORD_ARGON2ID);
        self::assertTrue((new MachineCredential(id: 'c', clientName: 'n', secretHash: $plain))->verifySecret('s3cret'));
        self::assertFalse((new MachineCredential(id: 'c', clientName: 'n', secretHash: $plain, ownerUserId: 'alice'))->verifySecret('s3cret'));
        self::assertFalse((new MachineCredential(id: 'c', clientName: 'n', secretHash: MachineCredential::ACCOUNT_HASH_MARK . $plain))->verifySecret('s3cret'));
        self::assertNotNull($store->findById($issued->credential->getId()));
    }

    /** Two requests that read a never-used token report one first use; a report that failed is made again. */
    #[Test]
    public function the_first_use_is_reported_by_one_request_and_again_if_it_was_lost(): void
    {
        [$store, $issuer] = $this->issuer();
        $token = $issuer->issueForAccount('alice', 'museum', 'claude desktop')->token;
        $accounts = ['alice' => new PatAccount('alice', 'museum')];
        // The fake never writes first_used_at to the row: every read looks never-used, as two
        // requests that read it at once do.

        $failing = new PatEvents(fail: true);
        self::assertTrue($this->authenticate($store, $token, 'museum', $accounts, $failing)?->success, 'a lost report fails no request');
        self::assertSame([], $failing->seen);

        $events = new PatEvents();
        $this->authenticate($store, $token, 'museum', $accounts, $events);
        $this->authenticate($store, $token, 'museum', $accounts, $events);
        self::assertCount(1, array_filter($events->seen, static fn (object $e): bool => $e instanceof MachineCredentialFirstUsed));
    }

    /** A token issued while an owner acts as the account works as long as the act does, and is on its record. */
    #[Test]
    public function a_token_of_an_act_ends_with_the_act_and_every_request_is_recorded(): void
    {
        [$store, $issuer] = $this->issuer();
        $issued = $issuer->issueForAct(self::ACT, 'alice', 'museum', 'support', new \DateTimeImmutable('+30 minutes'));
        $accounts = ['alice' => new PatAccount('alice', 'museum')];
        $acts = new PatActs([self::ACT => ['alice', 'museum']]);

        self::assertSame(self::ACT, $issued->credential->getActId());
        self::assertSame(['mcp'], $issued->credential->getScopes());
        self::assertSame(self::ACT, $issued->credential->revoke()->recordUsage(new \DateTimeImmutable())->getActId(), 'the act stays with the token');
        $result = $this->authenticate($store, $issued->token, 'museum', $accounts, acts: $acts);
        self::assertTrue($result?->success);
        self::assertSame('alice', $result->user instanceof MachinePrincipal ? $result->user->actingAccountId() : null);
        self::assertSame([[self::ACT, 'POST /mcp']], $acts->done);

        $acts->live = [self::ACT => ['alice', 'library']];
        self::assertFalse($this->authenticate($store, $issued->token, 'museum', $accounts, acts: $acts)?->success, 'an act on another site');
        self::assertFalse($this->authenticate($store, $issued->token, 'museum', $accounts, acts: new PatActs([]))?->success, 'the act ended');
        self::assertFalse($this->authenticate($store, $issued->token, 'museum', $accounts)?->success, 'nothing knows the acts');
        self::assertCount(1, $acts->done, 'a refused request is not recorded as done');
    }

    /** The account's journal is written from these events, and the account made no token. */
    #[Test]
    public function a_token_of_an_act_is_not_reported_as_the_account_s_own(): void
    {
        [$store, $issuer, $events] = $this->issuer();
        $issued = $issuer->issueForAct(self::ACT, 'alice', 'museum', 'support', new \DateTimeImmutable('+30 minutes'));
        $acts = new PatActs([self::ACT => ['alice', 'museum']]);
        self::assertTrue($this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], $events, $acts)?->success);
        $issuer->revoke($issued->credential);
        self::assertSame([], $events->seen);

        $issuer->revoke($issuer->issueForAccount('alice', 'museum', 'claude desktop')->credential);
        self::assertCount(2, $events->seen, 'the account\'s own is reported');
    }

    #[Test]
    public function a_request_of_an_act_that_cannot_be_recorded_is_refused(): void
    {
        [$store, $issuer] = $this->issuer();
        $issued = $issuer->issueForAct(self::ACT, 'alice', 'museum', 'support', new \DateTimeImmutable('+30 minutes'));
        $acts = new PatActs([self::ACT => ['alice', 'museum']], fail: true);

        self::assertFalse($this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], acts: $acts)?->success);
        $kept = $store->findById($issued->credential->getId());
        self::assertNotNull($kept);
        self::assertNull($kept->getLastUsedAt());
    }

    #[Test]
    public function the_account_s_own_token_asks_no_act_and_an_act_cannot_be_taken_off_one(): void
    {
        [$store, $issuer] = $this->issuer();
        $acts = new PatActs([]);
        $own = $issuer->issueForAccount('alice', 'museum', 'claude desktop');
        self::assertNull($own->credential->getActId());
        self::assertTrue($this->authenticate($store, $own->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], acts: $acts)?->success);
        self::assertSame([], $acts->done);

        $issued = $issuer->issueForAct(self::ACT, 'alice', 'museum', 'support', new \DateTimeImmutable('+30 minutes'));
        $secret = substr($issued->token, strlen($issued->credential->getId()) + 1);
        $stored = $issued->credential->getSecretHash();
        self::assertTrue($issued->credential->verifySecret($secret));
        self::assertFalse(password_verify($secret, $stored), 'a release without acts refuses it');
        self::assertFalse((new MachineCredential(id: 'c', clientName: 'n', secretHash: $stored))->verifySecret($secret), 'an act without an account');

        foreach (['', 'a$b', 'x y', "a\n"] as $bad) {
            try {
                $issuer->issueForAct($bad, 'alice', 'museum', 'support', new \DateTimeImmutable('+30 minutes'));
                self::fail('issued for ' . json_encode($bad));
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Not an act id.', $e->getMessage());
            }
        }
    }

    /** A listener that fails never costs the one-time token (review, api#48). */
    #[Test]
    public function a_failing_listener_still_returns_the_token(): void
    {
        [$store, $issuer] = $this->issuer(new PatEvents(fail: true));
        $issued = $issuer->issueForAccount('alice', 'museum', 'claude desktop');

        self::assertNotSame('', $issued->token);
        self::assertNotNull($store->findById($issued->credential->getId()));
        self::assertTrue($issuer->revokeForAccount($issued->credential->getId(), 'alice')?->isRevoked());
    }

    #[Test]
    public function a_service_credential_acts_as_nobody(): void
    {
        $principal = new MachinePrincipal(new MachineCredential(id: 'c', clientName: 'erp', secretHash: 'h', scopes: ['orders:read']));

        self::assertNull($principal->actingAccountId());
    }

    /** @return array{0: PatCredentials, 1: MachineCredentialIssuer, 2: PatEvents} */
    private function issuer(?PatEvents $events = null): array
    {
        $store = new PatCredentials();
        $events ??= new PatEvents();
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $store);
        (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events);

        return [$store, $issuer, $events];
    }

    /** @param array<string, AuthenticatableInterface>|null $accounts null = no user provider */
    private function authenticate(PatCredentials $store, string $token, string $tenant, ?array $accounts, ?PatEvents $events = null, ?PatActs $acts = null, ?AccountAccessInterface $kept = null): ?AuthResult
    {
        $handler = new MachineAuthHandler();
        (new \ReflectionProperty($handler, 'credentials'))->setValue($handler, $store);
        (new \ReflectionProperty($handler, 'tenantContextStore'))->setValue($handler, new PatTenantStore(new PatTenantContext($tenant)));
        if ($accounts !== null) {
            (new \ReflectionProperty($handler, 'users'))->setValue($handler, new PatUsers($accounts));
        }
        if ($kept !== null) {
            (new \ReflectionProperty($handler, 'accounts'))->setValue($handler, $kept);
            $issuer = new MachineCredentialIssuer();
            (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $store);
            (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events ?? new PatEvents());
            (new \ReflectionProperty($handler, 'issuer'))->setValue($handler, $issuer);
        }
        if ($acts !== null) {
            (new \ReflectionProperty($handler, 'acts'))->setValue($handler, $acts);
        }
        if ($events !== null) {
            (new \ReflectionProperty($handler, 'events'))->setValue($handler, $events);
        }

        return $handler->handle(new class (new Request('POST', '/mcp', ['Authorization' => 'Bearer ' . $token], [], [], [], [])) {
            public function __construct(private readonly Request $request) {}
            public function getHttpRequest(): Request { return $this->request; }
        });
    }
}

final class PatEvents implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $seen = [];

    public function __construct(private bool $fail = false) {}

    /** @param array<string, mixed> $payload */
    public function create(string $eventClass, array $payload): object
    {
        return new $eventClass();
    }

    public function dispatch(object $event): void
    {
        if ($this->fail) {
            throw new \RuntimeException('the journal is down');
        }
        $this->seen[] = $event;
    }

    public function addPostDispatchHook(callable $hook): void
    {
    }
}

final class PatActs implements ActAccessInterface
{
    /** @var list<array{string, string}> */
    public array $done = [];

    /** @param array<string, array{string, string}> $live act => [account, site] */
    public function __construct(public array $live, private bool $fail = false) {}

    public function admit(string $actId, string $accountId, string $tenantId, string $action, \DateTimeImmutable $now): bool
    {
        if ($this->fail) {
            throw new \RuntimeException('the store is down');
        }
        if (($this->live[$actId] ?? null) !== [$accountId, $tenantId]) {
            return false;
        }
        $this->done[] = [$actId, $action];

        return true;
    }
}

final class PatKeptAccounts implements AccountAccessInterface
{
    /** @var list<array{string, string}> */
    public array $asked = [];

    public function __construct(private ?bool $may) {}

    public function mayAct(string $accountId, string $tenantId): ?bool
    {
        $this->asked[] = [$accountId, $tenantId];

        return $this->may;
    }
}

final class PatUsers implements UserProviderInterface
{
    /** @param array<string, AuthenticatableInterface> $accounts */
    public function __construct(private array $accounts) {}

    public function findById(string $id): ?AuthenticatableInterface
    {
        return $this->accounts[$id] ?? null;
    }
}

final class PatAccount implements AuthenticatableInterface
{
    public function __construct(private string $id, private string $tenantId) {}

    public function getId(): string { return $this->id; }
    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): mixed { return $this->id; }
    public function getTenantId(): string { return $this->tenantId; }
}

final class PatAccountWithoutSite implements AuthenticatableInterface
{
    public function __construct(private string $id) {}

    public function getId(): string { return $this->id; }
    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): mixed { return $this->id; }
}

final class PatCredentials implements MachineCredentialRepositoryInterface, MachineCredentialFirstUseClaimInterface
{
    /** @var array<string, MachineCredential> */
    private array $byId = [];
    /** @var array<string, true> */
    private array $firstUsed = [];
    public bool $isReadOnly = false;

    public function findById(string $id): ?MachineCredential { return $this->byId[$id] ?? null; }
    public function claimFirstUse(string $credentialId, \DateTimeImmutable $at): bool
    {
        if (isset($this->firstUsed[$credentialId])) {
            return false;
        }
        $this->firstUsed[$credentialId] = true;

        return true;
    }
    public function releaseFirstUse(string $credentialId): void { unset($this->firstUsed[$credentialId]); }
    public function findByClientName(string $clientName): ?MachineCredential { return null; }
    public function save(MachineCredential $credential): void { $this->byId[$credential->getId()] = $credential; }
    public function update(MachineCredential $credential): void
    {
        $this->isReadOnly && throw new \RuntimeException('The database is read-only.');
        $this->byId[$credential->getId()] = $credential;
    }
    public function findAllActive(?string $tenantId = null): array { return array_values($this->byId); }
}

final class PatTenantContext implements TenantContextInterface
{
    public function __construct(private string $tenantId) {}
    public function getTenantId(): string { return $this->tenantId; }
    public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface { return null; }
    public function hasLayer(TenantLayerInterface $layer): bool { return false; }
}

final class PatTenantStore implements TenantContextStoreInterface
{
    public function __construct(private ?TenantContextInterface $context) {}
    public function get(): TenantContextInterface { return $this->context ?? throw new \LogicException('no tenant'); }
    public function tryGet(): ?TenantContextInterface { return $this->context; }
    public function set(TenantContextInterface $context): void { $this->context = $context; }
    public function clear(): void { $this->context = null; }
}

#[RequiresScope('mcp')]
final class PatMcpPayload
{
}

final class PatOpenPayload
{
}
