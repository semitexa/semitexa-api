<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Mapper;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthTokenResourceModel;
use Semitexa\Api\Domain\Model\OAuthToken;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: OAuthTokenResourceModel::class, domainModel: OAuthToken::class)]
final class OAuthTokenMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof OAuthTokenResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new OAuthToken(
            id: $resourceModel->id,
            grantId: $resourceModel->grantId,
            kind: $resourceModel->kind,
            tokenHash: $resourceModel->tokenHash,
            expiresAt: $resourceModel->expiresAt,
            createdAt: $resourceModel->createdAt,
            usedAt: $resourceModel->usedAt,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof OAuthToken || throw new \InvalidArgumentException('Unexpected domain model.');

        return new OAuthTokenResourceModel(
            id: $domainModel->getId(),
            grantId: $domainModel->getGrantId(),
            kind: $domainModel->getKind(),
            tokenHash: $domainModel->getTokenHash(),
            expiresAt: $domainModel->getExpiresAt(),
            createdAt: $domainModel->getCreatedAt(),
            usedAt: $domainModel->getUsedAt(),
        );
    }
}
