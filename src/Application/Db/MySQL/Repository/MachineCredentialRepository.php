<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Repository;

use Semitexa\Api\Application\Db\MySQL\Model\MachineCredentialResourceModel;
use Semitexa\Api\Domain\Contract\MachineCredentialFirstUseClaimInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialUsageRecorderInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Repository\DomainRepository;

#[SatisfiesRepositoryContract(of: MachineCredentialRepositoryInterface::class)]
final class MachineCredentialRepository implements MachineCredentialRepositoryInterface, MachineCredentialUsageRecorderInterface, MachineCredentialFirstUseClaimInterface, MachineCredentialOwnerStoreInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $repository = null;

    public function findById(string $id): ?MachineCredential
    {
        /** @var MachineCredential|null */
        return $this->repository()->findById($id);
    }

    public function findByClientName(string $clientName): ?MachineCredential
    {
        /** @var MachineCredential|null */
        return $this->repository()->query()
            ->where(MachineCredentialResourceModel::column('clientName'), \Semitexa\Orm\Query\Operator::Equals, $clientName)
            ->whereNull(MachineCredentialResourceModel::column('revokedAt'))
            ->orderBy(MachineCredentialResourceModel::column('createdAt'), Direction::Desc)
            ->fetchOneAs(MachineCredential::class, $this->orm()->getMapperRegistry());
    }

    public function save(MachineCredential $credential): void
    {
        $this->repository()->insert($credential);
    }

    public function update(MachineCredential $credential): void
    {
        $this->repository()->update($credential);
    }

    public function recordUsage(string $credentialId, \DateTimeImmutable $at): void
    {
        $this->orm()->getAdapter()->execute(
            'UPDATE api_machine_credentials
             SET last_used_at = :at, request_count = request_count + 1
             WHERE id = :id AND revoked_at IS NULL',
            ['at' => $at->format('Y-m-d H:i:s'), 'id' => Uuid7::toBytes($credentialId)],
        );
    }

    public function claimFirstUse(string $credentialId, \DateTimeImmutable $at): bool
    {
        return $this->orm()->getQueryAdapter()->execute(
            'UPDATE api_machine_credentials
             SET first_used_at = :at
             WHERE id = :id AND first_used_at IS NULL AND revoked_at IS NULL',
            ['at' => $at->format('Y-m-d H:i:s'), 'id' => Uuid7::toBytes($credentialId)],
        )->rowCount === 1;
    }

    public function releaseFirstUse(string $credentialId): void
    {
        $this->orm()->getQueryAdapter()->execute(
            'UPDATE api_machine_credentials SET first_used_at = NULL WHERE id = :id',
            ['id' => Uuid7::toBytes($credentialId)],
        );
    }

    public function findOwnedBy(string $ownerUserId): array
    {
        if (trim($ownerUserId) === '') {
            return [];
        }
        /** @var list<MachineCredential> $credentials */
        $credentials = $this->repository()->query()
            ->where(MachineCredentialResourceModel::column('ownerUserId'), \Semitexa\Orm\Query\Operator::Equals, $ownerUserId)
            ->orderBy(MachineCredentialResourceModel::column('createdAt'), Direction::Desc)
            ->fetchAllAs(MachineCredential::class, $this->orm()->getMapperRegistry());

        return $credentials;
    }

    public function revokeAllOwnedBy(string $ownerUserId, \DateTimeImmutable $at): int
    {
        if (trim($ownerUserId) === '') {
            return 0;
        }

        return $this->orm()->getTransactionManager()->runWithRetry(static fn (DatabaseAdapterInterface $db): int => $db->execute(
            'UPDATE api_machine_credentials SET revoked_at = :at WHERE owner_user_id = :owner AND revoked_at IS NULL',
            ['at' => $at->format('Y-m-d H:i:s'), 'owner' => $ownerUserId],
        )->rowCount);
    }

    public function findAllActive(?string $tenantId = null): array
    {
        $query = $this->repository()->query()
            ->whereNull(MachineCredentialResourceModel::column('revokedAt'))
            ->orderBy(MachineCredentialResourceModel::column('createdAt'), Direction::Desc);

        if ($tenantId !== null) {
            $query->where(MachineCredentialResourceModel::column('tenantId'), \Semitexa\Orm\Query\Operator::Equals, $tenantId);
        }

        /** @var list<MachineCredential> $credentials */
        $credentials = $query->fetchAllAs(MachineCredential::class, $this->orm()->getMapperRegistry());

        return $credentials;
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(
            MachineCredentialResourceModel::class,
            MachineCredential::class,
        );
    }

    private function orm(): OrmManager
    {
        return $this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . self::class . '.');
    }
}
