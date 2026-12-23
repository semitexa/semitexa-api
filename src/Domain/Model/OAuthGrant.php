<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Model;

/**
 * What a member granted a client on consent: to act as the member at one resource of one site.
 * Every token issued under it works only while it stands, so revoking this one row ends them all.
 */
final readonly class OAuthGrant
{
    public function __construct(
        private string $id,
        private string $codeHash,
        /** The SHA-256 of what every refresh token of the grant starts with. */
        private string $refreshKeyHash,
        private string $tenantId,
        private string $clientId,
        private string $clientName,
        private string $accountId,
        private string $resource,
        private string $scope,
        private \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $lastUsedAt = null,
        private ?\DateTimeImmutable $revokedAt = null,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getRefreshKeyHash(): string
    {
        return $this->refreshKeyHash;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function getAccountId(): string
    {
        return $this->accountId;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }
}
