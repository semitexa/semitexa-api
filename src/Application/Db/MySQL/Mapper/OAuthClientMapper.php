<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Mapper;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthClientResourceModel;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: OAuthClientResourceModel::class, domainModel: OAuthClient::class)]
final class OAuthClientMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof OAuthClientResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');
        $redirectUris = array_values(array_filter($resourceModel->redirectUris, 'is_string'));
        $redirectUris !== [] || throw new \UnexpectedValueException('OAuth client ' . $resourceModel->id . ' has no redirect URI.');

        return new OAuthClient(
            id: $resourceModel->id,
            tenantId: $resourceModel->tenantId,
            clientName: $resourceModel->clientName,
            redirectUris: $redirectUris,
            createdAt: $resourceModel->createdAt,
            lastUsedAt: $resourceModel->lastUsedAt,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof OAuthClient || throw new \InvalidArgumentException('Unexpected domain model.');

        return new OAuthClientResourceModel(
            id: $domainModel->getId(),
            tenantId: $domainModel->getTenantId(),
            clientName: $domainModel->getClientName(),
            redirectUris: $domainModel->getRedirectUris(),
            createdAt: $domainModel->getCreatedAt(),
            lastUsedAt: $domainModel->getLastUsedAt(),
        );
    }
}
