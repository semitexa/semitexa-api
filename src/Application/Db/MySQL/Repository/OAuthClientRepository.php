<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Repository;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthClientResourceModel;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Orm\OrmManager;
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
        $row = $this->orm()->getQueryAdapter()->execute(
            'SELECT COUNT(*) AS n FROM api_oauth_clients WHERE tenant_id = :tenant',
            ['tenant' => $tenantId],
        )->fetchOne();

        $count = $row['n'] ?? 0;

        return is_numeric($count) ? (int) $count : 0;
    }

    public function purgeUnusedForTenant(string $tenantId, \DateTimeImmutable $before): int
    {
        return $this->orm()->getQueryAdapter()->execute(
            'DELETE FROM api_oauth_clients WHERE tenant_id = :tenant AND last_used_at IS NULL AND created_at < :before',
            ['tenant' => $tenantId, 'before' => $before->format('Y-m-d H:i:s')],
        )->rowCount;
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
