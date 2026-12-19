<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Integration\OAuth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\OAuthClientRepository;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Environment;
use Semitexa\Orm\OrmManager;

/**
 * Review, api#54: inside atomically() under MySQL's REPEATABLE READ, the eviction's candidate
 * SELECT read the transaction's snapshot. A client another registration deleted after the
 * snapshot was named again and again, and the DELETE that missed it never ended the loop. The
 * candidate is now a locking read, which reads the rows as they are.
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

    #[Test]
    public function a_client_another_registration_evicted_after_the_snapshot_is_not_chosen_again(): void
    {
        $clients = $this->repository($this->orm);
        $clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000001', $this->tenant, null, ['https://claude.ai/cb'], new \DateTimeImmutable('-3 hours')));
        $clients->save(new OAuthClient('0190a000-0000-7000-8000-000000000002', $this->tenant, null, ['https://claude.ai/cb'], new \DateTimeImmutable('-2 hours')));

        $evicted = $clients->atomically(function () use ($clients): bool {
            self::assertSame(2, $clients->countForTenant($this->tenant)); // the snapshot is taken here
            // Another registration evicts the oldest and commits.
            $this->other->getAdapter()->execute(
                'DELETE FROM api_oauth_clients WHERE id = :id',
                ['id' => $this->other->getAdapter()->execute('SELECT id FROM api_oauth_clients WHERE tenant_id = :t ORDER BY created_at ASC LIMIT 1', ['t' => $this->tenant])->fetchOne()['id'] ?? ''],
            );

            return $clients->evictOldestUnusedForTenant($this->tenant, new \DateTimeImmutable('-1 hour'));
        });

        self::assertTrue($evicted);
        self::assertSame(0, $this->repository($this->other)->countForTenant($this->tenant), 'the second one went, the first was already gone');
    }

    private function repository(OrmManager $orm): OAuthClientRepository
    {
        $clients = new OAuthClientRepository();
        (new \ReflectionProperty($clients, 'orm'))->setValue($clients, $orm);

        return $clients;
    }
}
