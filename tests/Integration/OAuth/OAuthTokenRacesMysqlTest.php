<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Integration\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthAuthorizationCodeRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthGrantRepository;
use Semitexa\Api\Application\Service\OAuth\IssuedOAuthTokens;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizationCodes;
use Semitexa\Api\Application\Service\OAuth\OAuthAuthorizeRequest;
use Semitexa\Api\Application\Service\OAuth\OAuthTokenRefused;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\OrmManager;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;

/** The same code, and the same refresh token, in several requests at once on InnoDB. */
final class OAuthTokenRacesMysqlTest extends TestCase
{
    use NeedsMysql;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const RESOURCE = 'https://shop.example/mcp';
    // RFC 7636 Appendix B.
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const REQUESTS = 5;

    private const TABLES = [
        'api_oauth_clients' => 'id BINARY(16) PRIMARY KEY, tenant_id VARCHAR(64), client_name VARCHAR(255) NULL, redirect_uris_json TEXT, created_at DATETIME, last_used_at DATETIME NULL',
        'api_oauth_codes' => 'id BINARY(16) PRIMARY KEY, code_hash VARCHAR(64) UNIQUE, tenant_id VARCHAR(64), client_id VARCHAR(36), account_id VARCHAR(64), redirect_uri VARCHAR(2000),'
            . ' code_challenge VARCHAR(128), resource VARCHAR(2000), scope VARCHAR(255), expires_at DATETIME, created_at DATETIME, redeemed_at DATETIME NULL',
        'api_oauth_grants' => 'id BINARY(16) PRIMARY KEY, code_hash VARCHAR(64) UNIQUE, refresh_key_hash VARCHAR(64) UNIQUE, tenant_id VARCHAR(64), client_id VARCHAR(36), client_name VARCHAR(255), account_id VARCHAR(64),'
            . ' resource VARCHAR(2000), scope VARCHAR(255), created_at DATETIME, last_used_at DATETIME NULL, revoked_at DATETIME NULL',
        'api_machine_credentials' => 'id BINARY(16) PRIMARY KEY, client_name VARCHAR(255), secret_hash LONGTEXT, scopes_json JSON, tenant_id VARCHAR(64) NULL, created_at DATETIME, request_count INT, revoked_at DATETIME NULL,'
            . ' owner_user_id VARCHAR(64) NULL',
        'api_oauth_tokens' => 'id BINARY(16) PRIMARY KEY, grant_id VARCHAR(36), kind VARCHAR(8), token_hash VARCHAR(64) UNIQUE, expires_at DATETIME, created_at DATETIME, used_at DATETIME NULL',
    ];

    /** @var list<string> */
    private array $created = [];

    private string $tenant = '';

    protected function setUp(): void
    {
        $orm = new OrmManager();
        $this->skipWithoutMysql($orm);
        foreach (self::TABLES as $table => $columns) {
            if (!is_array($orm->getAdapter()->execute("SHOW TABLES LIKE '{$table}'")->fetchOne())) {
                $orm->getAdapter()->execute("CREATE TABLE {$table} ({$columns}) ENGINE=InnoDB");
                $this->created[] = $table;
            }
        }
        $orm->shutdown();
        $this->tenant = 'race-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if ($this->tenant === '') {
            return;
        }
        $orm = new OrmManager();
        $adapter = $orm->getAdapter();
        foreach ($adapter->execute('SELECT id FROM api_oauth_grants WHERE tenant_id = :t', ['t' => $this->tenant])->rows as $row) {
            if (is_string($row['id'])) {
                $adapter->execute('DELETE FROM api_oauth_tokens WHERE grant_id = :g', ['g' => Uuid7::fromBytes($row['id'])]);
            }
        }
        foreach (['api_oauth_grants', 'api_oauth_codes', 'api_oauth_clients', 'api_machine_credentials'] as $table) {
            $adapter->execute("DELETE FROM {$table} WHERE tenant_id = :t", ['t' => $this->tenant]);
        }
        foreach ($this->created as $table) {
            $adapter->execute('DROP TABLE IF EXISTS ' . $table);
        }
        $orm->shutdown();
    }

    #[Test]
    public function requests_that_repeat_a_refresh_at_once_are_all_answered_and_keep_the_grant(): void
    {
        $now = new \DateTimeImmutable();
        $this->inCoroutines(function (OAuthTokens $tokens, OAuthClient $client, string $code) use ($now): void {
            $first = $tokens->fromCode($code, $client, self::REDIRECT, self::RESOURCE, self::VERIFIER, $now);
            $answers = $this->atOnce(fn (): IssuedOAuthTokens => $tokens->refresh($first->refreshToken, $client->getId(), $this->tenant, dirname(self::RESOURCE), null, $now));

            self::assertCount(self::REQUESTS, $answers);
            foreach ($answers as $answer) {
                self::assertNotNull($tokens->accessTo($answer->accessToken, $this->tenant, self::RESOURCE, $now));
            }
        });
    }

    #[Test]
    public function requests_that_repeat_a_code_at_once_leave_its_grant_revoked(): void
    {
        $now = new \DateTimeImmutable();
        $this->inCoroutines(function (OAuthTokens $tokens, OAuthClient $client, string $code, OrmManager $orm) use ($now): void {
            $this->atOnce(static fn (): IssuedOAuthTokens => $tokens->fromCode($code, $client, self::REDIRECT, self::RESOURCE, self::VERIFIER, $now));

            $grants = $orm->getAdapter()->execute('SELECT revoked_at IS NOT NULL AS revoked FROM api_oauth_grants WHERE tenant_id = :t', ['t' => $this->tenant])->rows;
            self::assertSame([['revoked' => 1]], $grants, 'one grant, ended by the copies');
        });
    }

    /** Review, api#57: the grants were ended between the code's use and its grant, which then stood. */
    #[Test]
    public function a_code_being_used_while_the_accounts_grants_are_ended_leaves_none_standing(): void
    {
        $now = new \DateTimeImmutable();
        $this->inCoroutines(function (OAuthTokens $tokens, OAuthClient $client, string $code, OrmManager $orm) use ($now): void {
            $both = new WaitGroup(2);
            $orders = [];
            $used = new Channel(1);
            Coroutine::create(function () use ($orm, $tokens, $client, $code, $now, $both, $used, &$orders): void {
                // The exchange, held open after it used the code.
                try {
                    $orm->getTransactionManager()->run(function () use ($tokens, $client, $code, $now, $used, &$orders): void {
                        $tokens->fromCode($code, $client, self::REDIRECT, self::RESOURCE, self::VERIFIER, $now);
                        $used->push(true);
                        Coroutine::sleep(0.1);
                        $orders[] = 'granted';
                    });
                } catch (\Throwable $e) {
                    $orders[] = $e->getMessage();
                    // Not if it is full: the other side has its answer, or no longer waits for one.
                    $used->push(false, 0.001);
                } finally {
                    $both->done();
                }
            });
            Coroutine::create(static function () use ($tokens, $now, $both, $used, &$orders): void {
                try {
                    if ($used->pop(10) !== true) {
                        $orders[] = 'the code was not used in time';

                        return;
                    }
                    $tokens->revokeAllOf('alice', $now);
                    $orders[] = 'ended';
                } catch (\Throwable $e) {
                    $orders[] = $e->getMessage();
                } finally {
                    $both->done();
                }
            });
            $both->wait();

            self::assertSame(['granted', 'ended'], $orders, 'the end waits for the code in use');
            $grants = $orm->getAdapter()->execute('SELECT revoked_at IS NOT NULL AS revoked FROM api_oauth_grants WHERE tenant_id = :t', ['t' => $this->tenant])->rows;
            self::assertSame([['revoked' => 1]], $grants);
        });
    }

    /** Review, api#57: a caller's transaction that had read before the grant was stored did not see it. */
    #[Test]
    public function a_grant_stored_after_the_ending_transaction_first_read_is_ended_too(): void
    {
        $now = new \DateTimeImmutable();
        $this->inCoroutines(function (OAuthTokens $tokens, OAuthClient $client, string $code, OrmManager $orm) use ($now): void {
            $told = new class () implements EventDispatcherInterface {
                /** @var list<string> */
                public array $ended = [];
                /** @param array<string, mixed> $payload */
                public function create(string $eventClass, array $payload): object { throw new \LogicException('not used'); }
                public function dispatch(object $event): void { $this->ended[] = $event instanceof MachineCredentialRevoked ? (string) $event->getAccountId() : $event::class; }
                public function addPostDispatchHook(callable $hook): void {}
            };
            $read = new Channel(1);
            $stored = new Channel(1);
            Coroutine::create(static function () use ($tokens, $client, $code, $now, $read, $stored): void {
                try {
                    $inTime = $read->pop(10) === true;
                    if ($inTime) {
                        $tokens->fromCode($code, $client, self::REDIRECT, self::RESOURCE, self::VERIFIER, $now);
                    }
                    $stored->push($inTime);
                } catch (\Throwable) {
                    $stored->push(false);
                }
            });
            $orm->getTransactionManager()->run(function (DatabaseAdapterInterface $db) use ($tokens, $now, $read, $stored, $told): void {
                self::assertSame([['level' => 'REPEATABLE-READ']], $db->query('SELECT @@transaction_isolation AS level')->fetchAll(), 'another level sees the grant without the lock');
                $db->query('SELECT COUNT(*) FROM api_oauth_grants')->fetchAll();
                $read->push(true);
                self::assertTrue($stored->pop(10));
                self::set($tokens, 'events', $told);
                $tokens->revokeAllOf('alice', $now);
            });
            self::assertSame(['alice'], $told->ended, 'and the journal is told');

            $grants = $orm->getAdapter()->execute('SELECT revoked_at IS NOT NULL AS revoked FROM api_oauth_grants WHERE tenant_id = :t', ['t' => $this->tenant])->rows;
            self::assertSame([['revoked' => 1]], $grants);
        });
    }

    /** @return iterable<string, array{string, string, \Closure(OrmManager, string): mixed}> */
    public static function whatAnAccountHasSetUp(): iterable
    {
        $now = new \DateTimeImmutable();
        yield 'its codes' => ['api_oauth_codes', '1 = 1', static fn (OrmManager $orm, string $account): mixed => self::over($orm, new OAuthAuthorizationCodeRepository())->removeAllOf($account)];
        yield 'its grants' => ['api_oauth_grants', 'revoked_at IS NULL', static fn (OrmManager $orm, string $account): mixed => self::over($orm, new OAuthGrantRepository())->revokeAllOf($account, $now)];
        yield 'its tokens' => ['api_machine_credentials', 'revoked_at IS NULL', static fn (OrmManager $orm, string $account): mixed => self::over($orm, new MachineCredentialRepository())->revokeAllOwnedBy($account, $now)];
    }

    /**
     * A password is reset once: what a deadlock with a refresh had left standing nobody ended later.
     *
     * @param \Closure(OrmManager, string): mixed $end
     */
    #[Test]
    #[DataProvider('whatAnAccountHasSetUp')]
    public function what_an_account_has_set_up_is_ended_through_a_deadlock(string $table, string $standing, \Closure $end): void
    {
        $this->inCoroutines(function (OAuthTokens $tokens, OAuthClient $client, string $code, OrmManager $orm) use ($table, $standing, $end): void {
            $owner = $table === 'api_machine_credentials' ? 'owner_user_id' : 'account_id';
            $left = fn (string $account): int => count($orm->getAdapter()->execute("SELECT id FROM {$table} WHERE {$owner} = :a AND tenant_id = :t AND {$standing}", ['a' => $account, 't' => $this->tenant])->rows);

            // The same wait without a second try is the one InnoDB ends: this is a deadlock.
            self::assertInstanceOf(DeadlockException::class, $this->inADeadlock($orm, $table, 'bob', static fn (): mixed => $orm->getTransactionManager()->run(
                static fn (DatabaseAdapterInterface $db): mixed => $db->execute("DELETE FROM {$table} WHERE {$owner} = 'bob'"),
            )));
            self::assertSame(2, $left('bob'));

            self::assertNull($this->inADeadlock($orm, $table, 'carol', static fn (): mixed => $end($orm, 'carol')));
            self::assertSame([0, 2], [$left('carol'), $left('bob')]);
        });
    }

    /**
     * Runs $end while another request holds the second of $account's two rows and then asks for the first.
     *
     * @return \Throwable|null what $end ran into
     */
    private function inADeadlock(OrmManager $orm, string $table, string $account, \Closure $end): ?\Throwable
    {
        $rows = [Uuid7::toBytes(Uuid7::generate()), Uuid7::toBytes(Uuid7::generate())];
        sort($rows);
        foreach ($rows as $id) {
            $this->insert($orm->getAdapter(), $table, $account, $id);
        }
        $held = new Channel(1);
        $other = new Channel(1);
        Coroutine::create(function () use ($orm, $table, $rows, $held, $other): void {
            try {
                $orm->getTransactionManager()->run(function (DatabaseAdapterInterface $db) use ($orm, $table, $rows, $held): void {
                    // InnoDB ends the one that has changed less.
                    for ($i = 0; $i < 20; $i++) {
                        $this->insert($db, $table, 'dave', Uuid7::toBytes(Uuid7::generate()));
                    }
                    $db->execute("SELECT id FROM {$table} WHERE id = :id FOR UPDATE", ['id' => $rows[1]]);
                    $held->push(true);
                    for ($i = 0; $orm->getAdapter()->execute("SELECT id FROM {$table} WHERE id = :id FOR UPDATE SKIP LOCKED", ['id' => $rows[0]])->rows !== []; $i++) {
                        $i < 500 ? Coroutine::sleep(0.01) : throw new \RuntimeException('the first row was not asked for');
                    }
                    $db->execute("SELECT id FROM {$table} WHERE id = :id FOR UPDATE", ['id' => $rows[0]]);
                });
                $other->push(null);
            } catch (\Throwable $e) {
                $held->push(false, 0.001);
                $other->push($e);
            }
        });
        self::assertTrue($held->pop(10));
        try {
            $end();
            $ended = null;
        } catch (\Throwable $e) {
            $ended = $e;
        }
        self::assertNull($other->pop(10), 'the other request goes on');

        return $ended;
    }

    private function insert(DatabaseAdapterInterface $db, string $table, string $account, string $id): void
    {
        $any = bin2hex($id) . bin2hex(random_bytes(4));
        $row = ['id' => $id, 'tenant_id' => $this->tenant, 'created_at' => '2026-01-01 00:00:00'] + match ($table) {
            'api_machine_credentials' => ['client_name' => 'token', 'secret_hash' => 'h', 'scopes_json' => '[]', 'request_count' => 0, 'owner_user_id' => $account],
            'api_oauth_codes' => ['redirect_uri' => self::REDIRECT, 'code_challenge' => self::CHALLENGE, 'expires_at' => '2030-01-01 00:00:00'],
            default => ['refresh_key_hash' => $any, 'client_name' => 'Claude'],
        };
        if ($table !== 'api_machine_credentials') {
            $row += ['code_hash' => $any, 'client_id' => 'c', 'account_id' => $account, 'resource' => self::RESOURCE, 'scope' => 'mcp'];
        }
        $db->execute(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', array_keys($row)), implode(', :', array_keys($row))), $row);
    }

    /**
     * @template T of object
     * @param T $repository
     * @return T
     */
    private static function over(OrmManager $orm, object $repository): object
    {
        self::set($repository, 'orm', $orm);

        return $repository;
    }

    /**
     * @param \Closure(): IssuedOAuthTokens $request
     * @return list<IssuedOAuthTokens> what the requests that were not refused got
     */
    private function atOnce(\Closure $request): array
    {
        $answers = [];
        $errors = [];
        $all = new WaitGroup(self::REQUESTS);
        for ($i = 0; $i < self::REQUESTS; $i++) {
            Coroutine::create(static function () use ($request, $all, &$answers, &$errors): void {
                try {
                    $answers[] = $request();
                } catch (OAuthTokenRefused) {
                } catch (\Throwable $e) {
                    $errors[] = $e::class . ': ' . $e->getMessage();
                }
                $all->done();
            });
        }
        $all->wait();
        self::assertSame([], $errors);

        return $answers;
    }

    /** @param \Closure(OAuthTokens, OAuthClient, string, OrmManager): void $test */
    private function inCoroutines(\Closure $test): void
    {
        $failure = null;
        Coroutine\run(function () use ($test, &$failure): void {
            $orm = new OrmManager();
            try {
                $clients = new OAuthClientRepository();
                $codeRows = new OAuthAuthorizationCodeRepository();
                $grants = new OAuthGrantRepository();
                foreach ([$clients, $codeRows, $grants] as $repository) {
                    self::set($repository, 'orm', $orm);
                }
                $codes = new OAuthAuthorizationCodes();
                self::set($codes, 'codes', $codeRows);
                self::set($codes, 'clients', $clients);
                $tokens = new OAuthTokens();
                self::set($tokens, 'codes', $codes);
                self::set($tokens, 'codeRows', $codeRows);
                self::set($tokens, 'grants', $grants);
                $client = new OAuthClient(Uuid7::generate(), $this->tenant, 'Claude', [self::REDIRECT], new \DateTimeImmutable());
                $clients->save($client);
                $code = $codes->issue(new OAuthAuthorizeRequest($client, $this->tenant, self::REDIRECT, self::CHALLENGE, self::RESOURCE, 'mcp', null), 'alice', new \DateTimeImmutable());
                $test($tokens, $client, $code, $orm);
            } catch (\Throwable $e) {
                $failure = $e;
            } finally {
                $orm->shutdown();
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function set(object $service, string $property, mixed $value): void
    {
        (new \ReflectionProperty($service, $property))->setValue($service, $value);
    }
}
