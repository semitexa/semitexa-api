<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Model;

/**
 * A client registered through OAuth dynamic client registration (RFC 7591), on one site.
 *
 * Public clients only: there is no secret, so the client id proves nothing on its own and
 * PKCE carries the proof at the token endpoint. The name is the client's own word, shown on
 * consent beside the full redirect host and never trusted for anything else.
 */
final readonly class OAuthClient
{
    /**
     * Redirect URIs of the connectors this framework is built for. A client whose every
     * redirect is one of them is shown as verified on consent; any other is "unverified".
     */
    public const VERIFIED_REDIRECTS = [
        'https://claude.ai/api/mcp/auth_callback',
        'https://chatgpt.com/connector_platform_oauth_redirect',
    ];

    /**
     * @param non-empty-list<string> $redirectUris
     */
    public function __construct(
        private string $id,
        private string $tenantId,
        private ?string $clientName,
        private array $redirectUris,
        private \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $lastUsedAt = null,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getTenantId(): string
    {
        return $this->tenantId;
    }

    public function getClientName(): ?string
    {
        return $this->clientName;
    }

    /** @return non-empty-list<string> */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function isVerified(): bool
    {
        return array_diff($this->redirectUris, self::VERIFIED_REDIRECTS) === [];
    }
}
