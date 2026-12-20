<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Mapper;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthAuthorizationCodeResourceModel;
use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;
use Semitexa\Orm\Attribute\AsMapper;
use Semitexa\Orm\Domain\Contract\ResourceModelMapperInterface;

#[AsMapper(resourceModel: OAuthAuthorizationCodeResourceModel::class, domainModel: OAuthAuthorizationCode::class)]
final class OAuthAuthorizationCodeMapper implements ResourceModelMapperInterface
{
    public function toDomain(object $resourceModel): object
    {
        $resourceModel instanceof OAuthAuthorizationCodeResourceModel || throw new \InvalidArgumentException('Unexpected resource model.');

        return new OAuthAuthorizationCode(
            id: $resourceModel->id,
            codeHash: $resourceModel->codeHash,
            tenantId: $resourceModel->tenantId,
            clientId: $resourceModel->clientId,
            accountId: $resourceModel->accountId,
            redirectUri: $resourceModel->redirectUri,
            codeChallenge: $resourceModel->codeChallenge,
            resource: $resourceModel->resource,
            scope: $resourceModel->scope,
            expiresAt: $resourceModel->expiresAt,
            createdAt: $resourceModel->createdAt,
            redeemedAt: $resourceModel->redeemedAt,
        );
    }

    public function toSourceModel(object $domainModel): object
    {
        $domainModel instanceof OAuthAuthorizationCode || throw new \InvalidArgumentException('Unexpected domain model.');

        return new OAuthAuthorizationCodeResourceModel(
            id: $domainModel->getId(),
            codeHash: $domainModel->getCodeHash(),
            tenantId: $domainModel->getTenantId(),
            clientId: $domainModel->getClientId(),
            accountId: $domainModel->getAccountId(),
            redirectUri: $domainModel->getRedirectUri(),
            codeChallenge: $domainModel->getCodeChallenge(),
            resource: $domainModel->getResource(),
            scope: $domainModel->getScope(),
            expiresAt: $domainModel->getExpiresAt(),
            createdAt: $domainModel->getCreatedAt(),
            redeemedAt: $domainModel->getRedeemedAt(),
        );
    }
}
