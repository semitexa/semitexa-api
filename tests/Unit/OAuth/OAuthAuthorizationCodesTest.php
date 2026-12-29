<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthAuthorizationCodeRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeError;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequest;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequestValidator;
use Semitexa\Api\Application\Service\OAuth\OAuthCodeRefused;
use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;

/** The authorization request is checked, and its code issued and redeemed once (O4a). */
final class OAuthAuthorizationCodesTest extends TestCase
{
    private const CLAUDE = 'https://claude.ai/api/mcp/auth_callback';
    private const NATIVE = 'http://127.0.0.1/callback';
    private const RESOURCE = 'https://shop.example/mcp';
    private const CLIENT = '0193e9a0-0000-7000-8000-000000000001';
    // RFC 7636 Appendix B.
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private OrmManager $orm;

    private OAuthClientRepository $clients;

    private OAuthAuthorizationCodeRepository $codeRows;

    private OAuthAuthorizeRequestValidator $validator;

    private OAuthAuthorizationCodes $codes;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $this->orm->getAdapter()->execute(
            'CREATE TABLE api_oauth_clients (
                id BLOB PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL, client_name VARCHAR(255) NULL,
                redirect_uris_json TEXT NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL
            )',
        );
        $this->orm->getAdapter()->execute(
            'CREATE TABLE api_oauth_codes (
                id BLOB PRIMARY KEY, code_hash VARCHAR(64) NOT NULL UNIQUE, tenant_id VARCHAR(64) NOT NULL,
                client_id VARCHAR(36) NOT NULL, account_id VARCHAR(64) NOT NULL, redirect_uri VARCHAR(2000) NOT NULL,
                code_challenge VARCHAR(128) NOT NULL, resource VARCHAR(2000) NOT NULL, scope VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, redeemed_at DATETIME NULL
            )',
        );
        $this->clients = new OAuthClientRepository();
        (new \ReflectionProperty($this->clients, 'orm'))->setValue($this->clients, $this->orm);
        $this->codeRows = new OAuthAuthorizationCodeRepository();
        (new \ReflectionProperty($this->codeRows, 'orm'))->setValue($this->codeRows, $this->orm);
        $this->validator = new OAuthAuthorizeRequestValidator();
        (new \ReflectionProperty($this->validator, 'clients'))->setValue($this->validator, $this->clients);
        $this->codes = new OAuthAuthorizationCodes();
        (new \ReflectionProperty($this->codes, 'codes'))->setValue($this->codes, $this->codeRows);
        (new \ReflectionProperty($this->codes, 'clients'))->setValue($this->codes, $this->clients);

        $this->now = new \DateTimeImmutable('2026-12-20 10:00:00');
        $this->clients->save(new OAuthClient(self::CLIENT, 'default', 'Claude', [self::CLAUDE, self::NATIVE], $this->now));
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
    }

    #[Test]
    public function a_complete_request_is_taken_as_asked(): void
    {
        $request = $this->validate(['state' => 'xyz']);

        self::assertSame(self::CLIENT, $request->client->getId());
        self::assertSame('default', $request->tenantId);
        self::assertSame(self::CLAUDE, $request->redirectUri);
        self::assertSame(self::CHALLENGE, $request->codeChallenge);
        self::assertSame(self::RESOURCE, $request->resource);
        self::assertSame('mcp', $request->scope);
        self::assertSame('xyz', $request->state);
        self::assertSame('claude.ai', $request->redirectHost());
    }

    #[Test]
    public function a_native_client_may_pick_its_loopback_port(): void
    {
        $request = $this->validate(['redirect_uri' => 'http://127.0.0.1:53211/callback']);

        self::assertSame('http://127.0.0.1:53211/callback', $request->redirectUri, 'the code goes back to the port it asked for');
        self::assertSame('127.0.0.1:53211', $request->redirectHost());
        foreach (['', ':1', ':65535'] as $port) {
            self::assertSame("http://127.0.0.1{$port}/callback", $this->validate(['redirect_uri' => "http://127.0.0.1{$port}/callback"])->redirectUri);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function shownOnThePage(): iterable
    {
        yield 'no client' => [['client_id' => null], 'This application is not registered on this site.'];
        yield 'an unknown client' => [['client_id' => '0193e9a0-0000-7000-8000-00000000ffff'], 'This application is not registered on this site.'];
        yield 'a client id as a list' => [['client_id' => [self::CLIENT]], 'This application is not registered on this site.'];
        yield 'no redirect' => [['redirect_uri' => null], 'The address this application asked to be sent back to is not one it registered.'];
        yield 'an unregistered redirect' => [['redirect_uri' => 'https://evil.example/cb'], 'The address this application asked to be sent back to is not one it registered.'];
        yield 'a registered redirect with more on it' => [['redirect_uri' => self::CLAUDE . '?x=1'], 'The address this application asked to be sent back to is not one it registered.'];
        yield 'https on another port' => [['redirect_uri' => 'https://claude.ai:8443/api/mcp/auth_callback'], 'The address this application asked to be sent back to is not one it registered.'];
        yield 'a loopback on another path' => [['redirect_uri' => 'http://127.0.0.1:53211/other'], 'The address this application asked to be sent back to is not one it registered.'];
        foreach (['1;x', '1\\', '+1', "1\u{a0}", '0', '01', '65536', '1:2', ' 1'] as $port) {
            yield 'a loopback with no port in ' . json_encode($port) => [['redirect_uri' => "http://127.0.0.1:{$port}/callback"], 'The address this application asked to be sent back to is not one it registered.'];
        }
        yield 'another loopback host' => [['redirect_uri' => 'http://localhost:53211/callback'], 'The address this application asked to be sent back to is not one it registered.'];
    }

    /** Registered before the port was looked at: asked for word for word, it is refused as well. */
    #[Test]
    #[TestWith(['http://localhost:1;x/cb', false])]
    #[TestWith(['https://claude.ai:+443/cb', false])]
    #[TestWith(['http://localhost:1/cb', true])]
    #[TestWith(['https://claude.ai/cb', true])]
    public function an_address_kept_from_before_needs_a_port_too(string $uri, bool $may): void
    {
        self::assertSame($may, OAuthAuthorizeRequestValidator::registered($uri, [$uri]));
    }

    /** @param array<string, mixed> $change */
    #[Test]
    #[DataProvider('shownOnThePage')]
    public function without_a_known_client_and_redirect_nothing_is_sent_anywhere(array $change, string $message): void
    {
        try {
            $this->validate($change);
            self::fail('the request was taken');
        } catch (OAuthAuthorizeError $e) {
            self::assertSame($message, $e->getMessage());
            self::assertNull($e->redirectUrl('https://shop.example'), 'refused on the page, never redirected');
        }
    }

    /** Review, api#55: a loopback registered in capitals may change its port too. */
    #[Test]
    public function a_loopback_registered_in_capitals_may_pick_its_port(): void
    {
        $this->clients->save(new OAuthClient('0193e9a0-0000-7000-8000-000000000003', 'default', 'Tool', ['HTTP://LOCALHOST/cb'], $this->now));

        $request = $this->validate(['client_id' => '0193e9a0-0000-7000-8000-000000000003', 'redirect_uri' => 'HTTP://LOCALHOST:53211/cb']);

        self::assertSame('HTTP://LOCALHOST:53211/cb', $request->redirectUri);
        $this->expectExceptionMessage('The address this application asked to be sent back to is not one it registered.');
        $this->validate(['client_id' => '0193e9a0-0000-7000-8000-000000000003', 'redirect_uri' => 'HTTP://LOCALHOST:53211/CB']);
    }

    /** Review, api#55: a client removed after its request was checked gets no code, and no code row is left. */
    #[Test]
    public function a_client_removed_since_the_check_gets_no_code(): void
    {
        $request = $this->validate();
        $this->orm->getAdapter()->execute('DELETE FROM api_oauth_clients');

        try {
            $this->codes->issue($request, 'user-7', $this->now);
            self::fail('a code was issued');
        } catch (OAuthAuthorizeError $e) {
            self::assertSame('This application is not registered on this site.', $e->getMessage());
        }
        self::assertSame(0, (int) ($this->orm->getAdapter()->execute('SELECT COUNT(*) AS n FROM api_oauth_codes')->fetchOne()['n'] ?? -1));
    }

    /** Review, O4a: parse_url() reads a CR LF as "__"; a loopback redirect carrying one matches nothing. */
    #[Test]
    public function a_loopback_redirect_with_a_control_character_matches_nothing(): void
    {
        $this->clients->save(new OAuthClient('0193e9a0-0000-7000-8000-000000000002', 'default', 'Tool', ['http://localhost/cb__Set-Cookie:sid=x'], $this->now));

        try {
            $this->validate(['client_id' => '0193e9a0-0000-7000-8000-000000000002', 'redirect_uri' => "http://localhost:1/cb\r\nSet-Cookie:sid=x", 'response_type' => 'token']);
            self::fail('the request was taken');
        } catch (OAuthAuthorizeError $e) {
            self::assertSame('The address this application asked to be sent back to is not one it registered.', $e->getMessage());
            self::assertNull($e->redirectUrl('https://shop.example'));
        }
    }

    /** Review, O4a and api#55: an over-long state is refused, not dropped, and sent back, so the client knows the answer is its own. */
    #[Test]
    public function an_over_long_state_is_refused(): void
    {
        try {
            $this->validate(['state' => str_repeat('s', 1001)]);
            self::fail('the request was taken');
        } catch (OAuthAuthorizeError $e) {
            self::assertSame('invalid_request', $e->error);
            self::assertSame(self::CLAUDE . '?error=invalid_request&error_description=state%20is%20at%20most%201000%20characters.&state=' . str_repeat('s', 1001) . '&iss=https%3A%2F%2Fshop.example', $e->redirectUrl('https://shop.example'));
        }
    }

    #[Test]
    public function another_sites_client_is_not_known_here(): void
    {
        $this->expectExceptionMessage('This application is not registered on this site.');

        $this->validator->validate($this->query(), 'other-site', self::RESOURCE);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function sentToTheClient(): iterable
    {
        yield 'a token response type' => [['response_type' => 'token'], 'unsupported_response_type'];
        yield 'no PKCE' => [['code_challenge_method' => null, 'code_challenge' => null], 'invalid_request'];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain', 'code_challenge' => self::VERIFIER], 'invalid_request'];
        yield 'a challenge that is no S256' => [['code_challenge' => 'short'], 'invalid_request'];
        yield 'no resource' => [['resource' => null], 'invalid_target'];
        yield "another site's resource" => [['resource' => 'https://other.example/mcp'], 'invalid_target'];
        yield 'another scope' => [['scope' => 'admin'], 'invalid_scope'];
        yield 'a scope as a list' => [['scope' => ['admin']], 'invalid_request'];
    }

    /** @param array<string, mixed> $change */
    #[Test]
    #[DataProvider('sentToTheClient')]
    public function past_the_client_and_redirect_the_error_goes_back_to_it(array $change, string $error): void
    {
        try {
            $this->validate($change + ['state' => 'a b']);
            self::fail('the request was taken');
        } catch (OAuthAuthorizeError $e) {
            self::assertSame($error, $e->error);
            $url = (string) $e->redirectUrl('https://shop.example');
            self::assertStringStartsWith(self::CLAUDE . '?error=' . $error . '&error_description=', $url);
            self::assertStringEndsWith('&state=a%20b&iss=https%3A%2F%2Fshop.example', $url);
        }
    }

    #[Test]
    public function a_code_is_redeemed_once_for_what_it_is_bound_to(): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);

        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $code, '256 bits, base64url');
        self::assertNull($this->codeRows->findByHash($code, 'default'), 'the code itself is not stored');
        $grant = $this->redeem($code);
        self::assertSame('user-7', $grant->getAccountId());
        self::assertSame(self::CLIENT, $grant->getClientId());
        self::assertSame('default', $grant->getTenantId());
        self::assertSame(self::RESOURCE, $grant->getResource());
        self::assertSame('mcp', $grant->getScope());
        self::assertEquals($this->now, $this->clients->findForTenant(self::CLIENT, 'default')?->getLastUsedAt(), 'a used client is never purged as unused');
    }

    /** Review 6430625843 (api#55): a code lives sixty seconds, a fall-back transition included. */
    #[Test]
    public function a_code_lives_sixty_seconds_across_a_clock_change(): void
    {
        // 01:59:30 EDT on 2026-11-01: a minute later the clock has gone back to 01:00:30 EST.
        $now = (new \DateTimeImmutable('@1793512770'))->setTimezone(new \DateTimeZone('America/New_York'));
        $code = $this->codes->issue($this->validate(), 'user-7', $now);

        $stored = $this->codeRows->findByHash(hash('sha256', $code), 'default');
        self::assertSame(1793512830, $stored?->getExpiresAt()->getTimestamp());
    }

    /** Review 6430355356 (api#55): a native prepare, which a transaction's adapter uses, refuses a name used twice. */
    #[Test]
    public function the_claim_names_each_parameter_once(): void
    {
        $sql = (new \ReflectionClassConstant(OAuthAuthorizationCodeRepository::class, 'CLAIM_SQL'))->getValue();
        self::assertIsString($sql);
        preg_match_all('/(?<!:):([a-z_]+)/', $sql, $names);

        self::assertSame(['redeemed_at', 'hash', 'tenant', 'now'], $names[1]);
    }

    /** Review 6429697404 (api#55): an issuance that fails leaves the client unused, so its slot can be reclaimed. */
    #[Test]
    public function a_failed_issuance_leaves_the_client_unused(): void
    {
        $failing = new class ($this->codeRows) implements OAuthAuthorizationCodeRepositoryInterface {
            public function __construct(private readonly OAuthAuthorizationCodeRepositoryInterface $real) {}

            public function save(OAuthAuthorizationCode $code): void { throw new \RuntimeException('the insert failed'); }

            public function claim(string $codeHash, string $tenantId, \DateTimeImmutable $now): ?OAuthAuthorizationCode { return $this->real->claim($codeHash, $tenantId, $now); }

            public function findByHash(string $codeHash, string $tenantId): ?OAuthAuthorizationCode { return $this->real->findByHash($codeHash, $tenantId); }

            public function removeAllOf(string $accountId): void { $this->real->removeAllOf($accountId); }

            public function purgeExpired(\DateTimeImmutable $before): int { return $this->real->purgeExpired($before); }
        };
        (new \ReflectionProperty($this->codes, 'codes'))->setValue($this->codes, $failing);

        try {
            $this->codes->issue($this->validate(), 'user-7', $this->now);
            self::fail('a code was issued');
        } catch (\RuntimeException $e) {
            self::assertSame('the insert failed', $e->getMessage());
        }
        $client = $this->clients->findForTenant(self::CLIENT, 'default');
        self::assertSame(self::CLIENT, $client?->getId());
        self::assertNull($client->getLastUsedAt(), 'the mark went back with the failed insert');
    }

    #[Test]
    public function a_second_redemption_is_refused_and_names_the_first(): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);
        $first = $this->redeem($code);

        try {
            $this->redeem($code);
            self::fail('redeemed twice');
        } catch (OAuthCodeRefused $e) {
            self::assertSame('invalid_grant', $e->error);
            self::assertSame('The authorization code was already used.', $e->getMessage());
            self::assertSame($first->getId(), $e->replayed?->getId(), 'what the first one granted is to be revoked');
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function mismatches(): iterable
    {
        yield 'another client' => [['client' => '0193e9a0-0000-7000-8000-00000000ffff'], 'The authorization code was issued to another client.'];
        yield 'another redirect' => [['redirect' => self::NATIVE], 'redirect_uri does not match the authorization request.'];
        yield 'another resource' => [['resource' => 'https://other.example/mcp'], 'resource does not match the authorization request.'];
        yield 'a wrong verifier' => [['verifier' => str_repeat('a', 43)], 'code_verifier does not match the code challenge.'];
        yield 'a verifier too short' => [['verifier' => substr(self::VERIFIER, 0, 42)], 'code_verifier does not match the code challenge.'];
    }

    /** @param array<string, string> $change */
    #[Test]
    #[DataProvider('mismatches')]
    public function a_request_that_does_not_repeat_the_binding_spends_the_code(array $change, string $message): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);

        try {
            $this->redeem($code, ...$change);
            self::fail('redeemed');
        } catch (OAuthCodeRefused $e) {
            self::assertSame($message, $e->getMessage());
            self::assertNull($e->replayed);
        }
        $this->expectExceptionMessage('The authorization code was already used.');
        $this->redeem($code);
    }

    #[Test]
    public function a_code_lives_a_minute(): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);

        $this->expectExceptionMessage('The authorization code expired.');
        $this->redeem($code, at: $this->now->modify('+60 seconds'));
    }

    /** Review, O4a: the ORM stores the expiry in UTC; a clock in any zone gives the same minute. */
    #[Test]
    public function a_code_lives_a_minute_whatever_the_zone_of_the_clock(): void
    {
        $west = new \DateTimeImmutable('2026-12-20 05:00:00', new \DateTimeZone('America/New_York'));
        $east = new \DateTimeImmutable('2026-12-20 12:00:00', new \DateTimeZone('Europe/Kyiv'));

        self::assertSame('user-7', $this->redeem($this->codes->issue($this->validate(), 'user-7', $east), at: $east->modify('+10 seconds'))->getAccountId(), 'east of UTC it is not expired at once');
        $code = $this->codes->issue($this->validate(), 'user-7', $west);
        $this->expectExceptionMessage('The authorization code expired.');
        $this->redeem($code, at: $west->modify('+61 seconds'));
    }

    #[Test]
    public function a_code_is_redeemed_on_its_own_site_alone(): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);

        $this->expectExceptionMessage('Unknown authorization code.');
        $this->codes->redeem($code, self::CLIENT, self::CLAUDE, self::RESOURCE, self::VERIFIER, 'other-site', $this->now);
    }

    #[Test]
    public function expired_codes_are_purged(): void
    {
        $code = $this->codes->issue($this->validate(), 'user-7', $this->now);

        self::assertSame(0, $this->codeRows->purgeExpired($this->now));
        self::assertSame(1, $this->codeRows->purgeExpired($this->now->modify('+61 seconds')));
        $this->expectExceptionMessage('Unknown authorization code.');
        $this->redeem($code);
    }

    /** @param array<string, mixed> $change */
    private function validate(array $change = []): OAuthAuthorizeRequest
    {
        return $this->validator->validate($this->query($change), 'default', self::RESOURCE);
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function query(array $change = []): array
    {
        return array_filter($change + [
            'response_type' => 'code',
            'client_id' => self::CLIENT,
            'redirect_uri' => self::CLAUDE,
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function redeem(string $code, string $client = self::CLIENT, string $redirect = self::CLAUDE, string $resource = self::RESOURCE, string $verifier = self::VERIFIER, ?\DateTimeImmutable $at = null): OAuthAuthorizationCode
    {
        return $this->codes->redeem($code, $client, $redirect, $resource, $verifier, 'default', $at ?? $this->now->modify('+10 seconds'));
    }
}
