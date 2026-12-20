<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Repository;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthClientResourceModel;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\LockingRead;
use Semitexa\Orm\Repository\DomainRepository;

#[SatisfiesRepositoryContract(of: OAuthClientRepositoryInterface::class)]
final class OAuthClientRepository implements OAuthClientRepositoryInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $repository = null;

    public function save(OAuthClient $client): void
    {
        $this->repository()->insert($client);
    }

    public function findForTenant(string $clientId, string $tenantId): ?OAuthClient
    {
        // A client id is the client's word: anything but a canonical UUID finds nothing.
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientId) !== 1) {
            return null;
        }
        $client = $this->repository()->findById($clientId);

        return $client instanceof OAuthClient && $client->getTenantId() === $tenantId ? $client : null;
    }

    public function countForTenant(string $tenantId): int
    {
        $adapter = $this->orm()->getQueryAdapter();
        // Inside atomically() a locking read, so the count admission decides on is the rows as they
        // are, as the eviction's candidate is, not the transaction's snapshot (review, api#54).
        $row = $adapter->execute(
            'SELECT COUNT(*) AS n FROM api_oauth_clients WHERE tenant_id = :tenant' . ($adapter->inTransaction() ? LockingRead::clause($adapter) : ''),
            ['tenant' => $tenantId],
        )->fetchOne();

        $count = $row['n'] ?? 0;

        return is_numeric($count) ? (int) $count : 0;
    }

    public function markUsed(string $clientId, string $tenantId, \DateTimeImmutable $at): void
    {
        // One column, one statement: nothing else in the row is read and written back.
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $clientId) !== 1) {
            return;
        }
        $this->orm()->getQueryAdapter()->execute(
            'UPDATE api_oauth_clients SET last_used_at = :at WHERE id = :id AND tenant_id = :tenant',
            ['at' => self::utc($at), 'id' => Uuid7::toBytes($clientId), 'tenant' => $tenantId],
        );
    }

    public function purgeUnusedForTenant(string $tenantId, \DateTimeImmutable $before): int
    {
        return $this->orm()->getQueryAdapter()->execute(
            'DELETE FROM api_oauth_clients WHERE tenant_id = :tenant AND last_used_at IS NULL AND created_at < :before',
            ['tenant' => $tenantId, 'before' => self::utc($before)],
        )->rowCount;
    }

    public function evictOldestUnusedForTenant(string $tenantId, \DateTimeImmutable $before): bool
    {
        $adapter = $this->orm()->getQueryAdapter();
        // Read, then removed by id and only if still unused: MySQL refuses a DELETE that
        // selects from its own table, and a client used meanwhile must stay. A row another
        // registration removed or used first is not the end: the next oldest is tried, until one
        // goes or none is left, so false always means "none eligible" (review, api#52). This
        // ends: $before is fixed, so no row joins the eligible set while it runs, and every lost
        // attempt is a row that left it for good.
        // A locking read, so the candidate is read current, not from the transaction's snapshot:
        // inside atomically() under REPEATABLE READ a plain SELECT kept naming a row another
        // registration had already deleted, and the DELETE missing it forever never ended this
        // loop (review, api#54). SQLite has no row locks; its BEGIN IMMEDIATE serializes writers.
        $lock = LockingRead::clause($adapter);
        while (true) {
            $row = $adapter->execute(
                'SELECT id FROM api_oauth_clients WHERE tenant_id = :tenant AND last_used_at IS NULL AND created_at < :before ORDER BY created_at ASC LIMIT 1' . $lock,
                ['tenant' => $tenantId, 'before' => self::utc($before)],
            )->fetchOne();
            if (!is_array($row) || !isset($row['id'])) {
                return false;
            }
            if ($adapter->execute('DELETE FROM api_oauth_clients WHERE id = :id AND last_used_at IS NULL', ['id' => $row['id']])->rowCount === 1) {
                return true;
            }
        }
    }

    public function atomically(callable $work): mixed
    {
        // Replayed on a deadlock: two first registrations on an empty site both hold the gap the
        // locking count took, and InnoDB rolls one back when both insert (review, api#54). The work
        // is the count, the evictions and the insert, all rolled back with it, so a replay is whole.
        return $this->orm()->getTransactionManager()->runWithRetry(static fn (): mixed => $work());
    }

    /** As the ORM writes a DATETIME: in UTC (review, O4a). */
    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(OAuthClientResourceModel::class, OAuthClient::class);
    }

    private function orm(): OrmManager
    {
        return $this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . self::class . '.');
    }
}
