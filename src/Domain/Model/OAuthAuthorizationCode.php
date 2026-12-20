<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Model;

/**
 * An authorization code (OAuth 2.1 §4.1), as stored: its SHA-256, never the code itself.
 *
 * Bound to everything the authorization request settled: the client, the exact redirect URI,
 * the PKCE challenge, the member who consented, the site and the resource. The token endpoint
 * redeems it once, within its lifetime, for a request that repeats all of them.
 */
final readonly class OAuthAuthorizationCode
{
    public function __construct(
        private string $id,
        private string $codeHash,
        private string $tenantId,
        private string $clientId,
        private string $accountId,
        private string $redirectUri,
        private string $codeChallenge,
        private string $resource,
        private string $scope,
        private \DateTimeImmutable $expiresAt,
        private \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $redeemedAt = null,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getCodeHash(): string
    {
        return $this->codeHash;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getAccountId(): string
    {
        return $this->accountId;
    }

    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }

    public function getCodeChallenge(): string
    {
        return $this->codeChallenge;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRedeemedAt(): ?\DateTimeImmutable
    {
        return $this->redeemedAt;
    }
}
