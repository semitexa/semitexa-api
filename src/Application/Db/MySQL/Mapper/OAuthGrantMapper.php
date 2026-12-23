<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Mapper;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthGrantResourceModel;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: OAuthGrantResourceModel::class, domainModel: OAuthGrant::class)]
final class OAuthGrantMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof OAuthGrantResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new OAuthGrant(
            id: $resourceModel->id,
            codeHash: $resourceModel->codeHash,
            refreshKeyHash: $resourceModel->refreshKeyHash,
            tenantId: $resourceModel->tenantId,
            clientId: $resourceModel->clientId,
            clientName: $resourceModel->clientName,
            accountId: $resourceModel->accountId,
            resource: $resourceModel->resource,
            scope: $resourceModel->scope,
            createdAt: $resourceModel->createdAt,
            lastUsedAt: $resourceModel->lastUsedAt,
            revokedAt: $resourceModel->revokedAt,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof OAuthGrant || throw new \InvalidArgumentException('Unexpected domain model.');

        return new OAuthGrantResourceModel(
            id: $domainModel->getId(),
            codeHash: $domainModel->getCodeHash(),
            refreshKeyHash: $domainModel->getRefreshKeyHash(),
            tenantId: $domainModel->getTenantId(),
            clientId: $domainModel->getClientId(),
            clientName: $domainModel->getClientName(),
            accountId: $domainModel->getAccountId(),
            resource: $domainModel->getResource(),
            scope: $domainModel->getScope(),
            createdAt: $domainModel->getCreatedAt(),
            lastUsedAt: $domainModel->getLastUsedAt(),
            revokedAt: $domainModel->getRevokedAt(),
        );
    }
}
