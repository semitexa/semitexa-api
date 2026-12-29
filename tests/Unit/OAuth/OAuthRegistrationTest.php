<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthRegisterHandler;
use Semitexa\Api\Application\Payload\Request\OAuthRegisterPayload;
use Semitexa\Api\Application\Service\OAuth\OAuthClientMetadata;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthRegistrationError;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Exception\RateLimitException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/** OAuth dynamic client registration (RFC 7591): public clients, checked redirects, a bounded site (O3). */
final class OAuthRegistrationTest extends TestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';

    /** @var array<string, string|false> */
    private array $saved = [];

    private OrmManager $orm;

    private OAuthClientRepositoryInterface $clients;

    private RateLimiter $limiter;

    protected function setUp(): void
    {
        foreach ([OAuthIssuer::ENABLE, 'APP_URL'] as $key) {
            $this->saved[$key] = getenv($key);
        }
        putenv(OAuthIssuer::ENABLE . '=on');
        putenv('APP_URL=https://shop.example');

        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE api_oauth_clients (
                id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, client_name VARCHAR(255) NULL,
                redirect_uris_json TEXT NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL
            )',
        );
        $this->clients = new OAuthClientRepository();
        (new \ReflectionProperty($this->clients, 'orm'))->setValue($this->clients, $this->orm);

        $storage = new RateLimitStorage();
        $storage->use(new InMemoryRateLimitStore());
        $this->limiter = new RateLimiter();
        (new \ReflectionProperty($this->limiter, 'storage'))->setValue($this->limiter, $storage);
        (new \ReflectionProperty($this->limiter, 'request'))->setValue($this->limiter, new Request('POST', '/oauth/register', [], [], [], ['remote_addr' => '198.51.100.7'], []));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    #[Test]
    public function a_connector_registers_and_is_found_on_this_site_alone(): void
    {
        // Asked for authorization_code alone: registered with the server's grant set all the same.
        $response = $this->register(['client_name' => 'Claude', 'redirect_uris' => [self::CLAUDE], 'grant_types' => ['authorization_code']]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = $this->body($response);
        self::assertIsString($body['client_id'] ?? null);
        $clientId = $body['client_id'];
        unset($body['client_id'], $body['client_id_issued_at']);
        self::assertSame([
            'client_name' => 'Claude',
            'redirect_uris' => [self::CLAUDE],
            'grant_types' => OAuthClientMetadata::REGISTERED_GRANT_TYPES,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], $body);

        $client = $this->clients->findForTenant($clientId, 'default');
        self::assertSame([self::CLAUDE], $client?->getRedirectUris());
        self::assertSame('Claude', $client->getClientName());
        self::assertTrue($client->isVerified());
        self::assertNull($this->clients->findForTenant($clientId, 'other-site'), "another site's client id finds nothing");
        self::assertNull($this->clients->findForTenant('not-a-uuid', 'default'));
    }

    #[Test]
    public function a_refused_registration_says_why_in_rfc_7591_terms(): void
    {
        $response = $this->register(['redirect_uris' => ['javascript:alert(1)']]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('invalid_redirect_uri', $this->body($response)['error'] ?? null);
        self::assertSame(0, $this->clients->countForTenant('default'));

        $notJson = $this->register(null, '[1,2]');
        self::assertSame(['error' => 'invalid_client_metadata', 'error_description' => 'The body is a JSON object.'], $this->body($notJson));
    }

    #[Test]
    public function with_the_server_off_or_on_another_host_registration_is_not_there(): void
    {
        self::assertSame(404, $this->register(['redirect_uris' => [self::CLAUDE]], host: 'elsewhere.example')->getStatusCode());

        putenv(OAuthIssuer::ENABLE);
        self::assertSame(404, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());
        self::assertSame(0, $this->clients->countForTenant('default'));
    }

    /** tk-oauth-issuer-per-tenant: a site takes registrations at its own address, and they are its own. */
    #[Test]
    public function a_connector_registers_with_a_site_at_that_sites_address_alone(): void
    {
        foreach (['TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example', 'TENANT_MUSEUM_PUBLIC_DOMAIN' => 'museum.example'] as $key => $domain) {
            $this->saved[$key] = getenv($key);
            putenv("{$key}={$domain}");
        }

        foreach (['shop.example', 'museum.example'] as $elsewhere) {
            self::assertSame(404, $this->register(['redirect_uris' => [self::CLAUDE]], host: $elsewhere, site: 'cloud')->getStatusCode(), $elsewhere);
        }
        self::assertSame(201, $this->register(['redirect_uris' => [self::CLAUDE]], host: 'cloud.example', site: 'cloud')->getStatusCode());
        self::assertSame([1, 0, 0], array_map($this->clients->countForTenant(...), ['cloud', 'museum', 'default']));
    }

    #[Test]
    public function unused_clients_expire_and_a_full_site_refuses_more(): void
    {
        $this->clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000001', 'default', null, [self::CLAUDE], new \DateTimeImmutable('-2 days')));
        $this->clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000002', 'default', null, [self::CLAUDE], new \DateTimeImmutable('-2 days'), new \DateTimeImmutable('-1 hour')));
        $this->clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000003', 'default', null, [self::CLAUDE], new \DateTimeImmutable('-1 hour')));
        $this->clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000004', 'other', null, [self::CLAUDE], new \DateTimeImmutable('-2 days')));

        self::assertSame(1, $this->clients->purgeUnusedForTenant('default', new \DateTimeImmutable('-1 day')), 'only the old one never used');
        self::assertNotNull($this->clients->findForTenant('0190a000-0000-7000-8000-000000000002', 'default'), 'used: kept');
        self::assertNotNull($this->clients->findForTenant('0190a000-0000-7000-8000-000000000003', 'default'), 'young: kept');
        self::assertNotNull($this->clients->findForTenant('0190a000-0000-7000-8000-000000000004', 'other'), "another site's: kept");

        // Full: the oldest client never used makes room; one in use never does.
        for ($i = $this->clients->countForTenant('default'); $i < OAuthRegisterHandler::MAX_CLIENTS; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190b000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-' . (3000 - $i) . ' seconds'), $i === 2 ? null : new \DateTimeImmutable()));
        }
        self::assertSame(201, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());
        self::assertNull($this->clients->findForTenant('0190a000-0000-7000-8000-000000000003', 'default'), 'the oldest unused made room');
        self::assertNotNull($this->clients->findForTenant('0190b000-0000-7000-8000-000000000002', 'default'), 'a younger unused one stays');

        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS, $this->clients->countForTenant('default'));

        // A race left it two over: the next registration evicts back below the cap first.
        $this->clients->save(new OAuthClient('0190c000-0000-7000-8000-000000000001', 'default', null, [self::CLAUDE], new \DateTimeImmutable('-30 minutes')));
        $this->clients->save(new OAuthClient('0190c000-0000-7000-8000-000000000002', 'default', null, [self::CLAUDE], new \DateTimeImmutable('-20 minutes')));
        self::assertSame(201, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());
        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS, $this->clients->countForTenant('default'), 'the overshoot is taken back');

        $this->orm->getAdapter()->execute("UPDATE api_oauth_clients SET last_used_at = '2026-01-01 00:00:00'");
        $full = $this->register(['redirect_uris' => [self::CLAUDE]]);
        self::assertSame(503, $full->getStatusCode());
        self::assertSame('temporarily_unavailable', $this->body($full)['error'] ?? null);
        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS, $this->clients->countForTenant('default'));
    }

    /** Review, api#52: a JSON object where the metadata wants a list is refused, not read as one. */
    #[Test]
    public function an_object_where_a_list_belongs_is_refused(): void
    {
        $uris = $this->register(null, '{"redirect_uris":{"0":"https://claude.ai/api/mcp/auth_callback"}}');
        self::assertSame(400, $uris->getStatusCode());
        self::assertSame('invalid_redirect_uri', $this->body($uris)['error'] ?? null);

        $grants = $this->register(null, '{"redirect_uris":["https://claude.ai/api/mcp/auth_callback"],"grant_types":{"0":"authorization_code"}}');
        self::assertSame('invalid_client_metadata', $this->body($grants)['error'] ?? null);
        self::assertSame(0, $this->clients->countForTenant('default'));
    }

    /** Review, api#52: the limits count only where the route is there; elsewhere it stays a 404. */
    #[Test]
    public function registrations_are_limited_per_address_where_the_server_is_on_alone(): void
    {
        putenv(OAuthIssuer::ENABLE);
        foreach (range(1, 7) as $attempt) {
            self::assertSame(404, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode(), 'off, attempt ' . $attempt);
        }
        putenv(OAuthIssuer::ENABLE . '=on');

        foreach (range(1, OAuthRegisterHandler::RATE_LIMITS[0][0]) as $attempt) {
            self::assertSame(201, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode(), 'on, attempt ' . $attempt);
        }
        try {
            $this->register(['redirect_uris' => [self::CLAUDE]]);
            self::fail('a sixth registration in a minute passed');
        } catch (RateLimitException $e) {
            self::assertSame(429, $e->getStatusCode()->value);
            self::assertGreaterThan(0, $e->getRetryAfter());
        }
        self::assertSame(OAuthRegisterHandler::RATE_LIMITS[0][0], $this->clients->countForTenant('default'));
    }

    /** Review, api#52: a client registered minutes ago awaits its first use; the cap does not take it. */
    #[Test]
    public function a_client_awaiting_its_first_use_is_not_evicted(): void
    {
        $fresh = '0190d000-0000-7000-8000-000000000001';
        $this->clients->save(new OAuthClient($fresh, 'default', null, [self::CLAUDE], new \DateTimeImmutable('-1 minute')));
        for ($i = 1; $i < OAuthRegisterHandler::MAX_CLIENTS; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190e000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-2 hours'), new \DateTimeImmutable()));
        }

        self::assertSame(503, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());
        self::assertNotNull($this->clients->findForTenant($fresh, 'default'));
        self::assertFalse($this->clients->evictOldestUnusedForTenant('default', new \DateTimeImmutable('-10 minutes')));
        self::assertTrue($this->clients->evictOldestUnusedForTenant('default', new \DateTimeImmutable()), 'once old enough it may go');
    }

    /** Review, api#52: however many rows other requests take first, eviction goes on while one is eligible. */
    #[Test]
    public function eviction_keeps_trying_while_a_client_is_eligible(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190a000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-' . (6 - $i) . ' hours')));
        }
        $db = $this->orm->getAdapter();
        // Each of the first four deletes loses its row: another request used it just before.
        $db->execute('CREATE TABLE lost (n INTEGER NOT NULL)');
        $db->execute('INSERT INTO lost (n) VALUES (0)');
        $db->execute("CREATE TRIGGER lose BEFORE DELETE ON api_oauth_clients WHEN (SELECT n FROM lost) < 4 BEGIN UPDATE lost SET n = n + 1; UPDATE api_oauth_clients SET last_used_at = '2026-01-01 00:00:00' WHERE id = OLD.id; SELECT RAISE(IGNORE); END");

        self::assertTrue($this->clients->evictOldestUnusedForTenant('default', new \DateTimeImmutable('-10 minutes')));
        self::assertSame(5, $this->clients->countForTenant('default'), 'the fifth oldest went; the four used ones stayed');
        self::assertNull($this->clients->findForTenant('0190a000-0000-7000-8000-000000000004', 'default'));
        self::assertTrue($this->clients->evictOldestUnusedForTenant('default', new \DateTimeImmutable('-10 minutes')), 'the last unused one');
        self::assertFalse($this->clients->evictOldestUnusedForTenant('default', new \DateTimeImmutable('-10 minutes')), 'false means none is eligible');
        self::assertSame(4, $this->clients->countForTenant('default'));
    }

    /** Review, api#52: an eviction that lost its row to a registration that freed the room is recounted, not refused. */
    #[Test]
    public function an_eviction_lost_to_another_registration_is_recounted(): void
    {
        for ($i = 0; $i < OAuthRegisterHandler::MAX_CLIENTS; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190f000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-2 hours'), new \DateTimeImmutable()));
        }
        $real = $this->clients;
        // Another registration takes the one client this one chose and frees its slot first.
        $racing = new class ($real, $this->orm) implements OAuthClientRepositoryInterface {
            public function __construct(private readonly OAuthClientRepositoryInterface $real, private readonly OrmManager $orm) {}

            public function save(OAuthClient $client): void { $this->real->save($client); }

            public function findForTenant(string $clientId, string $tenantId): ?OAuthClient { return $this->real->findForTenant($clientId, $tenantId); }

            public function countForTenant(string $tenantId): int { return $this->real->countForTenant($tenantId); }
            public function markUsed(string $clientId, string $tenantId, \DateTimeImmutable $at): void { $this->real->markUsed($clientId, $tenantId, $at); }

            public function purgeUnusedForTenant(string $tenantId, \DateTimeImmutable $before): int { return $this->real->purgeUnusedForTenant($tenantId, $before); }

            public function evictOldestUnusedForTenant(string $tenantId, \DateTimeImmutable $before): bool
            {
                $this->orm->getAdapter()->execute('DELETE FROM api_oauth_clients WHERE id IN (SELECT id FROM api_oauth_clients ORDER BY created_at ASC LIMIT 1)');

                return false;
            }

            public function atomically(callable $work): mixed { return $this->real->atomically($work); }
        };
        $this->clients = $racing;
        try {
            self::assertSame(201, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());
        } finally {
            $this->clients = $real;
        }
        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS, $real->countForTenant('default'));
    }

    /** tk-oauth-eviction-commits-with-admission: a registration refused for room evicts nobody. */
    #[Test]
    public function a_refused_registration_leaves_every_client_it_evicted(): void
    {
        // Eleven over the cap, every one evictable: ten evictions leave it still full, so 503.
        for ($i = 0; $i < OAuthRegisterHandler::MAX_CLIENTS + 11; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190e000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-' . (7000 - $i) . ' seconds')));
        }

        self::assertSame(503, $this->register(['redirect_uris' => [self::CLAUDE]])->getStatusCode());

        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS + 11, $this->clients->countForTenant('default'));
        self::assertNotNull($this->clients->findForTenant('0190e000-0000-7000-8000-000000000000', 'default'), 'the oldest, evicted first, is back');
    }

    /** tk-oauth-eviction-commits-with-admission: an insert that fails takes its evictions back with it. */
    #[Test]
    public function a_registration_whose_insert_fails_leaves_every_client_it_evicted(): void
    {
        for ($i = 0; $i < OAuthRegisterHandler::MAX_CLIENTS; $i++) {
            $this->clients->save(new OAuthClient(sprintf('0190d000-0000-7000-8000-%012d', $i), 'default', null, [self::CLAUDE], new \DateTimeImmutable('-' . (7000 - $i) . ' seconds')));
        }
        $real = $this->clients;
        $this->clients = new class ($real) implements OAuthClientRepositoryInterface {
            public function __construct(private readonly OAuthClientRepositoryInterface $real) {}

            public function save(OAuthClient $client): void { throw new \RuntimeException('the insert failed'); }

            public function findForTenant(string $clientId, string $tenantId): ?OAuthClient { return $this->real->findForTenant($clientId, $tenantId); }

            public function countForTenant(string $tenantId): int { return $this->real->countForTenant($tenantId); }
            public function markUsed(string $clientId, string $tenantId, \DateTimeImmutable $at): void { $this->real->markUsed($clientId, $tenantId, $at); }

            public function purgeUnusedForTenant(string $tenantId, \DateTimeImmutable $before): int { return $this->real->purgeUnusedForTenant($tenantId, $before); }

            public function evictOldestUnusedForTenant(string $tenantId, \DateTimeImmutable $before): bool { return $this->real->evictOldestUnusedForTenant($tenantId, $before); }

            public function atomically(callable $work): mixed { return $this->real->atomically($work); }
        };
        try {
            $this->register(['redirect_uris' => [self::CLAUDE]]);
            self::fail('the failed insert was not thrown on');
        } catch (\RuntimeException $e) {
            self::assertSame('the insert failed', $e->getMessage());
        } finally {
            $this->clients = $real;
        }

        self::assertSame(OAuthRegisterHandler::MAX_CLIENTS, $real->countForTenant('default'));
        self::assertNotNull($real->findForTenant('0190d000-0000-7000-8000-000000000000', 'default'), 'the client it evicted is back');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'no redirect' => [[], 'invalid_redirect_uri'];
        yield 'empty list' => [['redirect_uris' => []], 'invalid_redirect_uri'];
        yield 'not a list' => [['redirect_uris' => self::CLAUDE], 'invalid_redirect_uri'];
        yield 'too many' => [['redirect_uris' => array_map(static fn (int $i): string => self::CLAUDE . '?n=' . $i, range(1, 6))], 'invalid_redirect_uri'];
        yield 'not a string' => [['redirect_uris' => [42]], 'invalid_redirect_uri'];
        yield 'javascript' => [['redirect_uris' => ['javascript:alert(1)']], 'invalid_redirect_uri'];
        yield 'data' => [['redirect_uris' => ['data:text/html,x']], 'invalid_redirect_uri'];
        yield 'custom scheme' => [['redirect_uris' => ['myapp://callback']], 'invalid_redirect_uri'];
        yield 'plain http' => [['redirect_uris' => ['http://shop.example/cb']], 'invalid_redirect_uri'];
        yield 'fragment' => [['redirect_uris' => [self::CLAUDE . '#x']], 'invalid_redirect_uri'];
        yield 'wildcard' => [['redirect_uris' => ['https://*.example/cb']], 'invalid_redirect_uri'];
        yield 'credentials' => [['redirect_uris' => ['https://user:pw@claude.ai/cb']], 'invalid_redirect_uri'];
        yield 'space' => [['redirect_uris' => ['https://claude.ai/a b']], 'invalid_redirect_uri'];
        yield 'confidential' => [['redirect_uris' => [self::CLAUDE], 'token_endpoint_auth_method' => 'client_secret_basic'], 'invalid_client_metadata'];
        yield 'implicit' => [['redirect_uris' => [self::CLAUDE], 'response_types' => ['token']], 'invalid_client_metadata'];
        yield 'client credentials' => [['redirect_uris' => [self::CLAUDE], 'grant_types' => ['client_credentials']], 'invalid_client_metadata'];
        yield 'grant not a string' => [['redirect_uris' => [self::CLAUDE], 'grant_types' => ['authorization_code', []]], 'invalid_client_metadata'];
        yield 'refresh alone' => [['redirect_uris' => [self::CLAUDE], 'grant_types' => ['refresh_token']], 'invalid_client_metadata'];
        yield 'bracketed text' => [['redirect_uris' => ['https://[not-an-ip]/cb']], 'invalid_redirect_uri'];
        yield 'no port' => [['redirect_uris' => ['http://localhost:1;x/cb']], 'invalid_redirect_uri'];
        yield 'no port, over TLS' => [['redirect_uris' => ['https://claude.ai:+443/cb']], 'invalid_redirect_uri'];
        yield 'a port past the last' => [['redirect_uris' => ['https://claude.ai:65536/cb']], 'invalid_redirect_uri'];
        yield 'bad host' => [['redirect_uris' => ['https://claude..ai/cb']], 'invalid_redirect_uri'];
        yield 'name not a string' => [['redirect_uris' => [self::CLAUDE], 'client_name' => ['x']], 'invalid_client_metadata'];
    }

    /** @param array<string, mixed> $request */
    #[Test]
    #[DataProvider('refused')]
    public function what_a_public_client_may_not_register_is_refused(array $request, string $error): void
    {
        try {
            OAuthClientMetadata::from($request, 'shop.example');
            self::fail('registered');
        } catch (OAuthRegistrationError $e) {
            self::assertSame($error, $e->error);
        }
    }

    #[Test]
    public function a_native_client_registers_a_loopback_redirect(): void
    {
        $metadata = OAuthClientMetadata::from(['redirect_uris' => ['http://127.0.0.1:33418/cb', 'http://[::1]/cb', 'http://localhost:8080/cb', 'https://[2001:db8::1]:8443', 'https://[2001:db8::1]:8443']], 'shop.example');

        self::assertSame(['http://127.0.0.1:33418/cb', 'http://[::1]/cb', 'http://localhost:8080/cb', 'https://[2001:db8::1]:8443'], $metadata->redirectUris, 'a repeat is kept once');
        self::assertNull($metadata->clientName);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function names(): iterable
    {
        yield 'plain' => ['Claude', 'Claude'];
        yield 'control characters go' => ["Chat\u{0007}GPT\u{202E}", 'ChatGPT'];
        yield 'whitespace folds' => ["  My \n  Agent ", 'My Agent'];
        yield 'cut to length' => [str_repeat('a', 80), str_repeat('a', OAuthClientMetadata::MAX_NAME_LENGTH)];
        yield 'url' => ['Visit https://evil.example', null];
        yield 'domain' => ['shop-support.com', null];
        yield 'email' => ['admin@shop', null];
        yield 'this site' => ['Shop Example Official', null];
        yield 'this site fullwidth' => ["\u{FF53}\u{FF48}\u{FF4F}\u{FF50} assistant", null];
        yield 'blank' => ["\u{0000} ", null];
    }

    #[Test]
    #[DataProvider('names')]
    public function a_client_name_is_shown_only_when_it_cannot_pass_for_an_address_or_this_site(string $name, ?string $shown): void
    {
        self::assertSame($shown, OAuthClientMetadata::from(['redirect_uris' => [self::CLAUDE], 'client_name' => $name], 'shop.example')->clientName);
    }

    #[Test]
    public function only_a_client_whose_every_redirect_is_a_known_connector_is_verified(): void
    {
        $at = new \DateTimeImmutable();
        self::assertTrue((new OAuthClient('id', 't', null, OAuthClient::VERIFIED_REDIRECTS, $at))->isVerified());
        self::assertFalse((new OAuthClient('id', 't', null, [self::CLAUDE, 'https://claude.ai.evil.example/cb'], $at))->isVerified());
        self::assertFalse((new OAuthClient('id', 't', null, ['http://127.0.0.1/cb'], $at))->isVerified());
    }

    /** @param array<string, mixed>|null $request */
    private function register(?array $request, ?string $raw = null, string $host = 'shop.example', ?string $site = null): ResourceResponse
    {
        $handler = new OAuthRegisterHandler();
        if ($site !== null) {
            (new \ReflectionProperty($handler, 'tenantContextStore'))->setValue($handler, new SiteOfItsOwnStore($site));
        }
        $content = $raw ?? json_encode($request, JSON_THROW_ON_ERROR);
        (new \ReflectionProperty($handler, 'request'))->setValue($handler, new Request('POST', '/oauth/register', ['Host' => $host, 'Content-Type' => 'application/json'], [], [], [], [], $content));
        (new \ReflectionProperty($handler, 'clients'))->setValue($handler, $this->clients);
        (new \ReflectionProperty($handler, 'limiter'))->setValue($handler, $this->limiter);

        return $handler->handle(new OAuthRegisterPayload(), new ResourceResponse());
    }

    /** @return array<mixed> */
    private function body(ResourceResponse $response): array
    {
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
