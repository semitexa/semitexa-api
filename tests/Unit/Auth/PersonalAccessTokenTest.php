<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Auth\MachineAuthHandler;
use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Pipeline\RequiresScopeListener;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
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
        $this->authenticate($store, $issued->token, 'museum', ['alice' => new PatAccount('alice', 'museum')], $events);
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
        // Revoking again journals nothing more.
        $issuer->revokeForAccount($id, 'alice');
        self::assertCount(2, $events->seen);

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

    #[Test]
    public function a_service_credential_acts_as_nobody(): void
    {
        $principal = new MachinePrincipal(new MachineCredential(id: 'c', clientName: 'erp', secretHash: 'h', scopes: ['orders:read']));

        self::assertNull($principal->actingAccountId());
    }

    /** @return array{0: PatCredentials, 1: MachineCredentialIssuer, 2: PatEvents} */
    private function issuer(): array
    {
        $store = new PatCredentials();
        $events = new PatEvents();
        $issuer = new MachineCredentialIssuer();
        (new \ReflectionProperty($issuer, 'credentials'))->setValue($issuer, $store);
        (new \ReflectionProperty($issuer, 'events'))->setValue($issuer, $events);

        return [$store, $issuer, $events];
    }

    /** @param array<string, AuthenticatableInterface>|null $accounts null = no user provider */
    private function authenticate(PatCredentials $store, string $token, string $tenant, ?array $accounts, ?PatEvents $events = null): ?AuthResult
    {
        $handler = new MachineAuthHandler();
        (new \ReflectionProperty($handler, 'credentials'))->setValue($handler, $store);
        (new \ReflectionProperty($handler, 'tenantContextStore'))->setValue($handler, new PatTenantStore(new PatTenantContext($tenant)));
        if ($accounts !== null) {
            (new \ReflectionProperty($handler, 'users'))->setValue($handler, new PatUsers($accounts));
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

    /** @param array<string, mixed> $payload */
    public function create(string $eventClass, array $payload): object
    {
        return new $eventClass();
    }

    public function dispatch(object $event): void
    {
        $this->seen[] = $event;
    }

    public function addPostDispatchHook(callable $hook): void
    {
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

final class PatCredentials implements MachineCredentialRepositoryInterface
{
    /** @var array<string, MachineCredential> */
    private array $byId = [];

    public function findById(string $id): ?MachineCredential { return $this->byId[$id] ?? null; }
    public function findByClientName(string $clientName): ?MachineCredential { return null; }
    public function save(MachineCredential $credential): void { $this->byId[$credential->getId()] = $credential; }
    public function update(MachineCredential $credential): void { $this->byId[$credential->getId()] = $credential; }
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
