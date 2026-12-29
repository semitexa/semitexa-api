<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthAuthorizationCodeRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthGrantRepository;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthRevokeHandler;
use Semitexa\Api\Application\Handler\PayloadHandler\OAuthTokenHandler;
use Semitexa\Api\Application\Payload\Request\OAuthRevokePayload;
use Semitexa\Api\Application\Payload\Request\OAuthTokenPayload;
use Semitexa\Api\Application\Service\Credential\AccountTokens;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Application\Service\Credential\RevokeDeletedAccountTokensListener;
use Semitexa\Api\Application\Service\Credential\RevokeDisabledAccountTokensListener;
use Semitexa\Api\Application\Service\Credential\RevokeResetAccountTokensListener;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequest;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthTokenRefused;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Auth\OAuthAccessTokenHandler;
use Semitexa\Api\Domain\Contract\TokenAccountAccessInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/** A code becomes a grant with tokens; one revoked row ends them all (O5). */
final class OAuthTokensTest extends TestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';
    private const RESOURCE = 'https://shop.example/mcp';
    private const CLIENT = '0193e9a0-0000-7000-8000-000000000001';
    private const OTHER_CLIENT = '0193e9a0-0000-7000-8000-000000000002';
    // RFC 7636 Appendix B.
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    /** @var array<string, string|false> */
    private array $saved = [];

    private OrmManager $orm;

    private OAuthClientRepository $clients;

    private OAuthAuthorizationCodes $codes;

    private OAuthTokens $tokens;

    private RateLimiter $limiter;

    /** @var \ArrayObject<int, object> */
    private \ArrayObject $journal;

    protected function setUp(): void
    {
        foreach ([OAuthIssuer::ENABLE => 'on', 'APP_URL' => 'https://shop.example'] as $key => $value) {
            $this->saved[$key] = getenv($key);
            putenv("{$key}={$value}");
        }
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'api_oauth_clients (id BLOB PRIMARY KEY, tenant_id VARCHAR(64), client_name VARCHAR(255) NULL, redirect_uris_json TEXT, created_at DATETIME, last_used_at DATETIME NULL)',
            'api_oauth_codes (id BLOB PRIMARY KEY, code_hash VARCHAR(64) UNIQUE, tenant_id VARCHAR(64), client_id VARCHAR(36), account_id VARCHAR(64), redirect_uri VARCHAR(2000),
                code_challenge VARCHAR(128), resource VARCHAR(2000), scope VARCHAR(255), expires_at DATETIME, created_at DATETIME, redeemed_at DATETIME NULL)',
            'api_oauth_grants (id BLOB PRIMARY KEY, code_hash VARCHAR(64) UNIQUE, refresh_key_hash VARCHAR(64) UNIQUE, tenant_id VARCHAR(64), client_id VARCHAR(36), client_name VARCHAR(255), account_id VARCHAR(64),
                resource VARCHAR(2000), scope VARCHAR(255), created_at DATETIME, last_used_at DATETIME NULL, revoked_at DATETIME NULL)',
            'api_oauth_tokens (id BLOB PRIMARY KEY, grant_id VARCHAR(36), kind VARCHAR(8), token_hash VARCHAR(64) UNIQUE, expires_at DATETIME, created_at DATETIME, used_at DATETIME NULL)',
        ] as $table) {
            $this->orm->getAdapter()->execute('CREATE TABLE ' . $table);
        }
        $this->clients = new OAuthClientRepository();
        $codeRows = new OAuthAuthorizationCodeRepository();
        $grants = new OAuthGrantRepository();
        foreach ([$this->clients, $codeRows, $grants] as $repository) {
            self::set($repository, 'orm', $this->orm);
        }
        $this->codes = new OAuthAuthorizationCodes();
        self::set($this->codes, 'codes', $codeRows);
        self::set($this->codes, 'clients', $this->clients);
        $this->journal = new \ArrayObject();
        $this->tokens = new OAuthTokens();
        self::set($this->tokens, 'codes', $this->codes);
        self::set($this->tokens, 'codeRows', $codeRows);
        self::set($this->tokens, 'grants', $grants);
        self::set($this->tokens, 'events', new OAuthJournal($this->journal));
        foreach ([self::CLIENT => 'Claude', self::OTHER_CLIENT => 'Other'] as $id => $name) {
            $this->clients->save(new OAuthClient($id, 'default', $name, [self::CLAUDE], new \DateTimeImmutable()));
        }
        $storage = new RateLimitStorage();
        $storage->use(new InMemoryRateLimitStore());
        $this->limiter = new RateLimiter();
        self::set($this->limiter, 'storage', $storage);
        self::set($this->limiter, 'request', new Request('POST', '/oauth/token', [], [], [], ['remote_addr' => '198.51.100.7'], []));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    /** Review, api#57: a list that could not be read for the journal left every grant standing. */
    #[Test]
    public function the_grants_end_even_when_they_cannot_be_listed_for_the_journal(): void
    {
        $now = new \DateTimeImmutable();
        $grants = $this->createMock(OAuthGrantRepositoryInterface::class);
        $grants->method('findStandingOf')->willThrowException(new \RuntimeException('Lock wait timeout exceeded'));
        $grants->expects(self::once())->method('revokeAllOf')->with('alice', $now);
        self::set($this->tokens, 'grants', $grants);

        $this->expectExceptionMessage('Lock wait timeout exceeded');
        $this->tokens->revokeAllOf('alice', $now);
    }

    #[Test]
    public function the_grants_end_even_when_the_codes_could_not_be_removed(): void
    {
        $now = new \DateTimeImmutable();
        $issued = $this->tokens->fromCode($this->code(), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);
        self::assertNotNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now));
        $codes = $this->createStub(OAuthAuthorizationCodeRepositoryInterface::class);
        $codes->method('removeAllOf')->willThrowException(new \RuntimeException('Lock wait timeout exceeded'));
        self::set($this->tokens, 'codeRows', $codes);

        try {
            $this->tokens->revokeAllOf('alice', $now);
            $told = null;
        } catch (\RuntimeException $e) {
            $told = $e->getMessage();
        }

        self::assertSame('Lock wait timeout exceeded', $told);
        self::assertNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now));
        self::assertSame([MachineCredentialIssued::class, MachineCredentialRevoked::class], array_map(get_class(...), $this->journal->getArrayCopy()), 'and the journal names it');
    }

    #[Test]
    public function a_grant_that_could_not_be_ended_is_not_reported_as_ended(): void
    {
        $now = new \DateTimeImmutable();
        $this->tokens->fromCode($this->code(), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);
        $rows = new OAuthGrantRepository();
        self::set($rows, 'orm', $this->orm);
        $grants = $this->createStub(OAuthGrantRepositoryInterface::class);
        $grants->method('findStandingOf')->willReturnCallback($rows->findStandingOf(...));
        $grants->method('revokeAllOf')->willThrowException(new \RuntimeException('Lock wait timeout exceeded'));
        self::set($this->tokens, 'grants', $grants);

        try {
            $this->tokens->revokeAllOf('alice', $now);
            $told = null;
        } catch (\RuntimeException $e) {
            $told = $e->getMessage();
        }

        self::assertSame('Lock wait timeout exceeded', $told);
        self::assertSame([MachineCredentialIssued::class], array_map(get_class(...), $this->journal->getArrayCopy()));
    }

    #[Test]
    public function a_code_becomes_tokens_that_act_as_the_member_at_the_resource_alone(): void
    {
        $response = $this->post($this->codeForm($this->code()));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $body = $this->body($response);
        self::assertSame(['Bearer', 3600, 'mcp'], [$body['token_type'], $body['expires_in'], $body['scope']]);
        $access = $body['access_token'];

        $result = $this->use($access);
        self::assertTrue($result?->success);
        $principal = $result->user;
        self::assertInstanceOf(MachinePrincipal::class, $principal);
        self::assertSame('alice', $principal->actingAccountId());

        self::assertFalse($this->use($access, path: '/api/orders')?->success, 'another route of the site');
        self::assertFalse($this->use($access, host: 'other.example')?->success, 'another host');
        self::assertNull($this->use($body['refresh_token']), 'a refresh token opens nothing');
        self::assertFalse($this->use($access, account: null)?->success, 'the account was disabled');
        self::assertFalse($this->use($access, account: new OAuthMember('alice', 'other-site'))?->success, 'an account of another site');
        self::assertTrue($this->use($access, account: null, kept: true)?->success, 'its keeper knows the account, the provider of the application does not');
        self::assertFalse($this->use($access, kept: false)?->success, 'its keeper says it is switched off, whatever that provider says');
        putenv(OAuthIssuer::ENABLE . '=off');
        self::assertFalse($this->use($access)?->success, 'the server was switched off');
        self::assertSame(404, $this->post([])->getStatusCode());
        self::assertNull($this->use('0193e9a0-0000-7000-8000-000000000009:secret'), 'a personal token is another handler\'s');

        self::assertSame([MachineCredentialIssued::class], array_map(get_class(...), $this->journal->getArrayCopy()));
        $stored = json_encode($this->orm->getAdapter()->query('SELECT token_hash, kind FROM api_oauth_tokens')->fetchAll(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString(hash('sha256', $access), $stored);
        self::assertStringNotContainsString($access, $stored);
    }

    /** The person said yes before the reset; the application came for its tokens after it, and renewed them later. */
    #[Test]
    public function an_application_is_as_old_as_the_yes_to_it(): void
    {
        $now = new \DateTimeImmutable();
        $body = $this->body($this->post($this->codeForm($this->code($now->modify('-30 seconds')))));
        self::assertTrue($this->use($body['access_token'], kept: true, countFrom: $now->modify('-40 seconds'))?->success);
        $renewed = $this->refreshed($body['refresh_token'], $now->modify('+1 hour'));
        self::assertNotNull($renewed);

        self::assertFalse($this->use($renewed->accessToken, kept: false, countFrom: $now->modify('-10 seconds'))?->success);
        self::assertTrue($this->use($renewed->accessToken, kept: true)?->success, 'an account that cannot act now ends nothing by it');
        self::assertFalse($this->use($renewed->accessToken, kept: true, countFrom: $now->modify('-10 seconds'))?->success, 'a renewed token is no newer');

        // Refused requests alone would have the application renew its tokens and ask for ever.
        self::assertNull($this->refreshed($renewed->refreshToken, $now->modify('+2 hours')), 'it is told, and asks the person again');
    }

    /** tk-oauth-issuer-per-tenant: two sites of one app, each an authorization server at its own address. */
    #[Test]
    public function what_one_site_granted_opens_nothing_on_another_and_ends_at_its_own_alone(): void
    {
        foreach (['TENANT_CLOUD_PUBLIC_DOMAIN' => 'cloud.example', 'TENANT_MUSEUM_PUBLIC_DOMAIN' => 'museum.example'] as $key => $domain) {
            $this->saved[$key] = getenv($key);
            putenv("{$key}={$domain}");
        }
        $client = new OAuthClient('0193e9a0-0000-7000-8000-000000000003', 'cloud', 'Claude', [self::CLAUDE], new \DateTimeImmutable());
        $this->clients->save($client);
        $resource = 'https://cloud.example/mcp';
        $code = $this->codes->issue(new OAuthAuthorizeRequest($client, 'cloud', self::CLAUDE, self::CHALLENGE, $resource, 'mcp', null), 'alice', new \DateTimeImmutable());
        $form = ['client_id' => $client->getId(), 'resource' => $resource] + $this->codeForm($code);

        self::assertSame([404, 404], [$this->post($form, 'shop.example', 'cloud')->getStatusCode(), $this->post($form, 'museum.example', 'cloud')->getStatusCode()]);
        self::assertSame('invalid_client', $this->body($this->post($form, 'museum.example', 'museum'))['error'] ?? null);
        $issued = $this->body($this->post($form, 'cloud.example', 'cloud'));

        $opens = fn (string $host, string $site): ?bool => $this->use($issued['access_token'], host: $host, account: new OAuthMember('alice', $site), site: $site)?->success;
        self::assertTrue($opens('cloud.example', 'cloud'));
        self::assertSame([false, false, false], [$opens('museum.example', 'museum'), $opens('museum.example', 'cloud'), $opens('cloud.example', 'museum')]);

        $end = ['token' => $issued['access_token'], 'client_id' => $client->getId()];
        self::assertSame([404, 404, 200], [$this->revoke($end, 'shop.example', 'cloud')->getStatusCode(), $this->revoke($end, 'cloud.example', 'museum')->getStatusCode(), $this->revoke($end, 'museum.example', 'museum')->getStatusCode()]);
        self::assertTrue($opens('cloud.example', 'cloud'), 'no other site ends it');
        self::assertSame(200, $this->revoke($end, 'cloud.example', 'cloud')->getStatusCode());
        self::assertFalse($opens('cloud.example', 'cloud'));
    }

    #[Test]
    public function a_code_used_twice_ends_what_it_granted(): void
    {
        $code = $this->code();
        $access = $this->body($this->post($this->codeForm($code)))['access_token'];
        self::assertTrue($this->use($access)?->success);

        $this->assertRefused('invalid_grant', $this->codeForm($code));
        self::assertFalse($this->use($access)?->success);
        self::assertInstanceOf(MachineCredentialRevoked::class, $this->journal[1] ?? null);
    }

    /** Review, api#57: the code was spent though its grant was not stored, and the retry was refused. */
    #[Test]
    public function a_code_whose_grant_could_not_be_stored_can_be_tried_again(): void
    {
        $code = $this->code();
        $this->orm->getAdapter()->execute("CREATE TRIGGER full BEFORE INSERT ON api_oauth_tokens BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        try {
            $this->tokens->fromCode($code, $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, new \DateTimeImmutable());
            $failure = null;
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        } finally {
            $this->orm->getAdapter()->execute('DROP TRIGGER full');
        }
        self::assertStringContainsString('disk full', (string) $failure);

        self::assertSame(200, $this->post($this->codeForm($code))->getStatusCode());
        self::assertSame([1, 2], [$this->rows('api_oauth_grants'), $this->rows('api_oauth_tokens')]);
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function badCodeRequests(): iterable
    {
        yield 'another verifier' => [['code_verifier' => str_repeat('a', 43)], 'invalid_grant'];
        yield 'no verifier' => [['code_verifier' => null], 'invalid_request'];
        yield 'another client' => [['client_id' => self::OTHER_CLIENT], 'invalid_grant'];
        yield 'an unknown client' => [['client_id' => 'nobody'], 'invalid_client'];
        yield 'another redirect' => [['redirect_uri' => self::CLAUDE . '/x'], 'invalid_grant'];
        yield 'another resource' => [['resource' => 'https://shop.example/api'], 'invalid_grant'];
        yield 'a resource elsewhere' => [['resource' => 'https://other.example/mcp'], 'invalid_target'];
        yield 'one at an address that begins as this one' => [['resource' => 'https://shop.example.evil/mcp'], 'invalid_target'];
        yield 'no resource' => [['resource' => null], 'invalid_request'];
        yield 'another grant type' => [['grant_type' => 'password'], 'unsupported_grant_type'];
        yield 'an unknown code' => [['code' => 'nope'], 'invalid_grant'];
    }

    /** @param array<string, string|null> $change */
    #[Test]
    #[DataProvider('badCodeRequests')]
    public function a_code_is_exchanged_only_as_it_was_asked_for(array $change, string $error): void
    {
        $this->assertRefused($error, array_filter([...$this->codeForm($this->code()), ...$change], static fn (?string $v): bool => $v !== null));
        self::assertSame(0, $this->rows('api_oauth_tokens'));
    }

    #[Test]
    public function a_refresh_token_is_renewed_once_and_a_copy_used_later_ends_the_grant(): void
    {
        $now = new \DateTimeImmutable();
        $first = $this->tokens->fromCode($this->code(), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);

        // Another client's, or another site's, request does not spend it.
        foreach ([[self::OTHER_CLIENT, 'default', null], [self::CLIENT, 'other-site', null], [self::CLIENT, 'default', 'https://shop.example/api']] as [$client, $tenant, $resource]) {
            self::assertNull($this->refreshed($first->refreshToken, $now, $client, $tenant, $resource));
        }
        self::assertNull($this->refreshed($first->accessToken, $now), 'an access token renews nothing');

        $second = $this->refreshed($first->refreshToken, $now->modify('+50 minutes'), resource: self::RESOURCE);
        self::assertNotNull($second);
        // The answer was lost and the client asks again at once.
        $retried = $this->refreshed($first->refreshToken, $now->modify('+50 minutes 20 seconds'));
        self::assertNotNull($retried);
        self::assertNotSame($second->accessToken, $retried->accessToken);
        self::assertNotNull($this->tokens->accessTo($second->accessToken, 'default', self::RESOURCE, $now->modify('+51 minutes')));

        self::assertNull($this->refreshed($first->refreshToken, $now->modify('+52 minutes')), 'a copy');
        foreach ([$first, $second, $retried] as $issued) {
            self::assertNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now->modify('+52 minutes')));
            self::assertNull($this->refreshed($issued->refreshToken, $now->modify('+52 minutes')));
        }
    }

    /** Review, api#59: what they would give opens nothing at the new address, and the site may come back to the old one. */
    #[Test]
    public function what_was_granted_at_an_old_address_of_the_site_is_neither_renewed_nor_spent(): void
    {
        $waiting = $this->codeForm($this->code());
        $renewal = ['grant_type' => 'refresh_token', 'refresh_token' => $this->body($this->post($this->codeForm($this->code())))['refresh_token'], 'client_id' => self::CLIENT];

        putenv('APP_URL=https://shop.exam'); // the old address begins with it
        $refused = [];
        foreach ([$renewal, [...$renewal, 'resource' => self::RESOURCE], [...$renewal, 'resource' => 'https://shop.exam/mcp'], $waiting] as $form) {
            $response = $this->post($form, 'shop.exam');
            $refused[] = [$response->getStatusCode(), $this->body($response)['error'] ?? null];
        }
        self::assertSame([[400, 'invalid_grant'], [400, 'invalid_grant'], [400, 'invalid_grant'], [400, 'invalid_target']], $refused);
        self::assertSame(2, $this->rows('api_oauth_tokens'));

        putenv('APP_URL=https://shop.example');
        self::assertSame([200, 200], [$this->post($renewal)->getStatusCode(), $this->post($waiting)->getStatusCode()]);
    }

    /** Review, api#57: the copy comes after the code's row is cleared away, or after the token's own expiry. */
    #[Test]
    public function a_late_copy_of_a_code_or_of_a_spent_refresh_token_still_ends_the_grant(): void
    {
        foreach (['code', 'refresh token'] as $copied) {
            $now = new \DateTimeImmutable();
            $code = $this->code($now);
            $first = $this->tokens->fromCode($code, $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);
            $renewed = $this->refreshed($first->refreshToken, $now->modify('+29 days'));
            self::assertNotNull($renewed);
            $renewed = $this->refreshed($renewed->refreshToken, $now->modify('+58 days'));
            self::assertNotNull($renewed);
            $late = $now->modify('+80 days');
            // Another connection's exchange clears away what expired.
            $this->tokens->fromCode($this->code($late), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $late);
            self::assertSame(2, $this->grantsWhere('revoked_at IS NULL'), 'cleaning up kept the grant in use');
            if ($copied === 'code') {
                try {
                    $this->tokens->fromCode($code, $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $late);
                    self::fail('exchanged again');
                } catch (OAuthTokenRefused $e) {
                    self::assertSame('Unknown authorization code.', $e->getMessage());
                }
            } else {
                self::assertNull($this->refreshed($first->refreshToken, $late));
            }
            self::assertNull($this->refreshed($renewed->refreshToken, $late), $copied);
            self::assertSame([1, 1], [$this->grantsWhere('revoked_at IS NULL'), $this->grantsWhere('revoked_at IS NOT NULL')], $copied);
            $this->orm->getAdapter()->execute('DELETE FROM api_oauth_grants');
        }
    }

    #[Test]
    public function tokens_expire_and_are_cleared_away_with_their_grant(): void
    {
        $now = new \DateTimeImmutable();
        $issued = $this->tokens->fromCode($this->code(), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);
        self::assertNotNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now->modify('+59 minutes')));
        self::assertNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now->modify('+3600 seconds')));
        self::assertNull($this->refreshed($issued->refreshToken, $now->modify('+2592000 seconds')));

        $later = $now->modify('+32 days');
        $this->tokens->fromCode($this->code($later), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $later);
        self::assertSame([1, 2], [
            $this->rows('api_oauth_grants'),
            $this->rows('api_oauth_tokens'),
        ]);
    }

    #[Test]
    public function a_reset_password_a_switched_off_account_and_a_deleted_one_end_the_grants(): void
    {
        $accountTokens = new AccountTokens();
        foreach (['credentials' => $this->createStub(MachineCredentialRepositoryInterface::class), 'issuer' => new MachineCredentialIssuer(), 'oauth' => $this->tokens] as $part => $value) {
            self::set($accountTokens, $part, $value);
        }
        $reset = new RevokeResetAccountTokensListener();
        self::set($reset, 'tokens', $accountTokens);
        $disabled = new RevokeDisabledAccountTokensListener();
        self::set($disabled, 'tokens', $accountTokens);
        $deleted = new RevokeDeletedAccountTokensListener();
        self::set($deleted, 'credentials', $this->createStub(MachineCredentialRepositoryInterface::class));
        self::set($deleted, 'oauth', $this->tokens);

        foreach ([[$reset, new UserPasswordReset('alice'), 1], [$disabled, new UserDisabled('alice'), 1], [$deleted, new UserDeleted('alice'), 0]] as [$listener, $event, $journaled]) {
            $now = new \DateTimeImmutable();
            $issued = $this->tokens->fromCode($this->code(), $this->client(), self::CLAUDE, self::RESOURCE, self::VERIFIER, $now);
            $this->journal->exchangeArray([]);
            $pending = $this->code();
            $listener->handle($event);

            self::assertNull($this->tokens->accessTo($issued->accessToken, 'default', self::RESOURCE, $now), $event::class);
            self::assertNull($this->refreshed($issued->refreshToken, $now), $event::class);
            self::assertCount($journaled, $this->journal, $event::class);
            $this->assertRefused('invalid_grant', $this->codeForm($pending));
        }
    }

    private function refreshed(string $token, \DateTimeImmutable $at, string $client = self::CLIENT, string $tenant = 'default', ?string $resource = null): ?\Semitexa\Api\Application\Service\OAuth\IssuedOAuthTokens
    {
        try {
            return $this->tokens->refresh($token, $client, $tenant, 'https://shop.example', $resource, $at);
        } catch (OAuthTokenRefused) {
            return null;
        }
    }

    private function grantsWhere(string $condition): int
    {
        return count($this->orm->getAdapter()->query('SELECT id FROM api_oauth_grants WHERE ' . $condition)->fetchAll());
    }

    private function rows(string $table): int
    {
        return count($this->orm->getAdapter()->query('SELECT id FROM ' . $table)->rows);
    }

    private function client(): OAuthClient
    {
        return $this->clients->findForTenant(self::CLIENT, 'default') ?? self::fail('no client');
    }

    private function code(?\DateTimeImmutable $at = null): string
    {
        return $this->codes->issue(new OAuthAuthorizeRequest($this->client(), 'default', self::CLAUDE, self::CHALLENGE, self::RESOURCE, 'mcp', null), 'alice', $at ?? new \DateTimeImmutable());
    }

    /** @return array<string, string> */
    private function codeForm(string $code): array
    {
        return ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::CLAUDE, 'resource' => self::RESOURCE, 'code_verifier' => self::VERIFIER];
    }

    /** @param array<string, string> $form */
    private function assertRefused(string $error, array $form): void
    {
        $response = $this->post($form);
        self::assertSame($error, $this->body($response)['error'] ?? null);
        self::assertSame($error === 'invalid_client' ? 401 : 400, $response->getStatusCode());
    }

    /** RFC 7009 (O6): either token ends the whole connection, and what is not this application's is not told apart. */
    #[Test]
    public function an_application_gives_its_connection_back_with_either_token(): void
    {
        foreach (['access_token', 'refresh_token'] as $kind) {
            $issued = $this->body($this->post($this->codeForm($this->code())));
            $before = $this->journal->count();
            foreach ([
                'another application' => ['token' => $issued[$kind], 'client_id' => self::OTHER_CLIENT],
                'the grant\'s key with another end' => ['token' => substr($issued['refresh_token'], 0, -43) . str_repeat('A', 43), 'client_id' => self::CLIENT],
                'a token nobody was given' => ['token' => 'smx_oat_nothing', 'client_id' => self::CLIENT],
            ] as $whose => $form) {
                $answer = $this->revoke($form);
                self::assertSame([200, '[]'], [$answer->getStatusCode(), $answer->getContent()], $whose);
                self::assertTrue($this->use($issued['access_token'])?->success, $whose);
            }

            $answer = $this->revoke(['token' => $issued[$kind], 'client_id' => self::CLIENT, 'token_type_hint' => 'nonsense']);
            self::assertSame([200, '[]', 'no-store'], [$answer->getStatusCode(), $answer->getContent(), $answer->getHeaders()['Cache-Control'] ?? null], $kind);
            self::assertFalse($this->use($issued['access_token'])?->success, $kind);
            self::assertNull($this->refreshed($issued['refresh_token'], new \DateTimeImmutable()), $kind);
            self::assertSame(200, $this->revoke(['token' => $issued[$kind], 'client_id' => self::CLIENT])->getStatusCode(), 'again');
            self::assertSame([MachineCredentialRevoked::class], array_map(static fn (object $e): string => $e::class, array_slice($this->journal->getArrayCopy(), $before)), 'told once');
        }
    }

    #[Test]
    public function a_token_of_another_site_and_a_request_without_one_end_nothing(): void
    {
        $issued = $this->body($this->post($this->codeForm($this->code())));
        foreach (['access_token', 'refresh_token'] as $kind) {
            $this->tokens->revokeByToken($issued[$kind], self::CLIENT, 'other', new \DateTimeImmutable());
        }
        foreach ([[], ['token' => $issued['access_token']], ['client_id' => self::CLIENT]] as $form) {
            $answer = $this->revoke($form);
            self::assertSame([400, 'invalid_request'], [$answer->getStatusCode(), $this->body($answer)['error']]);
        }
        self::assertSame(1, $this->grantsWhere('revoked_at IS NULL'), 'it stands');
        self::assertTrue($this->use($issued['access_token'])?->success);

        putenv(OAuthIssuer::ENABLE . '=off');
        self::assertSame(404, $this->revoke(['token' => $issued['access_token'], 'client_id' => self::CLIENT])->getStatusCode());
        self::assertSame(1, $this->grantsWhere('revoked_at IS NULL'), 'it stands');
    }

    /** @param array<string, string> $form */
    private function revoke(array $form, string $host = 'shop.example', ?string $site = null): ResourceResponse
    {
        $handler = new OAuthRevokeHandler();
        self::at($site, $handler);
        self::set($handler, 'request', new Request('POST', '/oauth/revoke', ['Host' => $host], [], $form, [], []));
        self::set($handler, 'tokens', $this->tokens);
        self::set($handler, 'limiter', $this->limiter);

        return $handler->handle(new OAuthRevokePayload(), new ResourceResponse());
    }

    /** @param array<string, string> $form */
    private function post(array $form, string $host = 'shop.example', ?string $site = null): ResourceResponse
    {
        $handler = new OAuthTokenHandler();
        self::at($site, $handler);
        self::set($handler, 'request', new Request('POST', '/oauth/token', ['Host' => $host], [], $form, [], []));
        self::set($handler, 'clients', $this->clients);
        self::set($handler, 'tokens', $this->tokens);
        self::set($handler, 'limiter', $this->limiter);

        return $handler->handle(new OAuthTokenPayload(), new ResourceResponse());
    }

    /** @return array<string, string> */
    private function body(ResourceResponse $response): array
    {
        /** @var array<string, string> $body */
        $body = json_decode($response->getContent(), true, 8, JSON_THROW_ON_ERROR);

        return $body;
    }

    private function use(string $token, string $path = '/mcp', string $host = 'shop.example', ?AuthenticatableInterface $account = new OAuthMember('alice', 'default'), ?string $site = null, ?bool $kept = null, ?\DateTimeImmutable $countFrom = null): ?AuthResult
    {
        $handler = new OAuthAccessTokenHandler();
        self::at($site, $handler);
        self::set($handler, 'tokens', $this->tokens);
        self::set($handler, 'users', new OAuthMembers($account));
        self::set($handler, 'accounts', new OAuthKeptAccount('alice', 'default', $kept, $countFrom));

        return $handler->handle(new class (new Request('POST', $path, ['Host' => $host, 'Authorization' => 'Bearer ' . $token], [], [], [], [])) {
            public function __construct(private readonly Request $request) {}
            public function getHttpRequest(): Request { return $this->request; }
        });
    }

    private static function at(?string $site, object $handler): void
    {
        if ($site !== null) {
            self::set($handler, 'tenantContextStore', new SiteOfItsOwnStore($site));
        }
    }

    private static function set(object $service, string $property, mixed $value): void
    {
        (new \ReflectionProperty($service, $property))->setValue($service, $value);
    }
}

final readonly class OAuthMember implements AuthenticatableInterface
{
    public function __construct(private string $id, private string $tenantId) {}
    public function getId(): string { return $this->id; }
    public function getAuthIdentifier(): string { return $this->id; }
    public function getAuthIdentifierName(): string { return 'id'; }
    public function getTenantId(): string { return $this->tenantId; }
}

final readonly class OAuthKeptAccount implements TokenAccountAccessInterface
{
    public function __construct(private string $id, private string $site, private ?bool $may, private ?\DateTimeImmutable $countFrom) {}
    public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): ?bool { return $this->countFrom !== null && $madeAt < $this->countFrom ? false : $this->mayAct($accountId, $tenantId); }
    public function mayAct(string $accountId, string $tenantId): ?bool { return [$accountId, $tenantId] === [$this->id, $this->site] ? $this->may : null; }
}

final readonly class OAuthMembers implements UserProviderInterface
{
    public function __construct(private ?AuthenticatableInterface $member) {}
    public function findById(string $id): ?AuthenticatableInterface { return $this->member; }
}

final class OAuthJournal implements EventDispatcherInterface
{
    /** @param \ArrayObject<int, object> $seen */
    public function __construct(private readonly \ArrayObject $seen) {}
    /** @param array<string, mixed> $payload */
    public function create(string $eventClass, array $payload): object { throw new \LogicException('Not used.'); }
    public function dispatch(object $event): void { $this->seen->append($event); }
    public function addPostDispatchHook(callable $hook): void {}
}
