<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Integration\OAuth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Environment;
use Semitexa\Orm\Exception\DeadlockException;
use Semitexa\Orm\Exception\LockWaitTimeoutException;
use Semitexa\Orm\OrmManager;

/**
 * Review, api#54: inside atomically() under MySQL's REPEATABLE READ, plain reads saw the
 * transaction's snapshot. A client another registration deleted after it was named again and
 * again by the eviction, and a count missed what others committed. The admission's count and
 * candidate are locking reads now, which read the rows as they are and hold the site's rows.
 */
final class EvictionReadsCurrentRowsMysqlTest extends TestCase
{
    private OrmManager $orm;
    private OrmManager $other;
    private string $tenant;
    private bool $created = false;

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        if ($this->orm->getDriver() !== 'mysql') {
            self::markTestSkipped('not MySQL: the snapshot a plain SELECT reads is InnoDB\'s');
        }
        $host = Environment::getEnvValue('DB_HOST');
        if ($host === null || $host === '') {
            self::markTestSkipped('DB_HOST not configured: the test needs the real database');
        }
        $this->other = new OrmManager();
        $exists = $this->orm->getAdapter()->execute("SHOW TABLES LIKE 'api_oauth_clients'")->fetchOne();
        if (!is_array($exists)) {
            $this->orm->getAdapter()->execute(
                'CREATE TABLE api_oauth_clients (id BINARY(16) NOT NULL PRIMARY KEY, tenant_id VARCHAR(64) NOT NULL,'
                . ' client_name VARCHAR(255) NULL, redirect_uris_json TEXT NOT NULL, created_at DATETIME NOT NULL,'
                . ' last_used_at DATETIME NULL) ENGINE=InnoDB',
            );
            $this->created = true;
        }
        $this->tenant = 'evict-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!isset($this->other)) {
            return;
        }
        if ($this->created) {
            $this->orm->getAdapter()->execute('DROP TABLE IF EXISTS api_oauth_clients');
        } else {
            $this->orm->getAdapter()->execute('DELETE FROM api_oauth_clients WHERE tenant_id = :t', ['t' => $this->tenant]);
        }
        $this->other->shutdown();
        $this->orm->shutdown();
    }

    /**
     * The admission counts with a locking read, so from its first count on, no other registration
     * evicts or inserts on that site until it commits: the count, the candidate and the insert
     * all see the same rows, and none is a stale snapshot (review, api#54).
     */
    #[Test]
    public function another_registration_waits_for_the_admission_in_progress(): void
    {
        $clients = $this->repository($this->orm);
        $clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000001', $this->tenant, null, ['https://claude.ai/cb'], new \DateTimeImmutable('-3 hours')));
        $clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000002', $this->tenant, null, ['https://claude.ai/cb'], new \DateTimeImmutable('-2 hours')));
        $this->other->getAdapter()->execute('SET SESSION innodb_lock_wait_timeout = 1');

        $evicted = $clients->atomically(function () use ($clients): bool {
            self::assertSame(2, $clients->countForTenant($this->tenant));
            try {
                $this->other->getAdapter()->execute('DELETE FROM api_oauth_clients WHERE tenant_id = :t LIMIT 1', ['t' => $this->tenant]);
                self::fail('another registration evicted while this admission held the site');
            } catch (LockWaitTimeoutException) {
            }

            return $clients->evictOldestUnusedForTenant($this->tenant, new \DateTimeImmutable('-1 hour'));
        });

        self::assertTrue($evicted);
        self::assertSame(1, $this->repository($this->other)->countForTenant($this->tenant), 'the oldest went, by this admission alone');
        self::assertNotNull($this->repository($this->other)->findForTenant('0190a000-0000-7000-8000-000000000002', $this->tenant));
    }

    /**
     * Two first registrations on an empty site both take the gap the locking count reads, and
     * InnoDB rolls one back when both insert. That one is replayed whole, not turned into an
     * error for the connector (review, api#54).
     */
    #[Test]
    public function an_admission_rolled_back_by_a_deadlock_is_replayed_whole(): void
    {
        $clients = $this->repository($this->orm);
        $attempts = 0;

        $saved = $clients->atomically(function () use ($clients, &$attempts): int {
            $clients->save(new OAuthClient(sprintf('0190a000-0000-7000-8000-%012d', 10 + ++$attempts), $this->tenant, null, ['https://claude.ai/cb'], new \DateTimeImmutable()));
            if ($attempts === 1) {
                throw new DeadlockException('Deadlock found when trying to get lock');
            }

            return $clients->countForTenant($this->tenant);
        });

        self::assertSame(2, $attempts);
        self::assertSame(1, $saved, 'the rolled-back attempt left nothing behind');
        self::assertNotNull($this->repository($this->other)->findForTenant('0190a000-0000-7000-8000-000000000012', $this->tenant));
    }

    private function repository(OrmManager $orm): OAuthClientRepository
    {
        $clients = new OAuthClientRepository();
        (new \ReflectionProperty($clients, 'orm'))->setValue($clients, $orm);

        return $clients;
    }
}
