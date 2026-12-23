<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Model;

/** An access or refresh token as stored: its SHA-256 (the token is 256 random bits), never the token. */
final readonly class OAuthToken
{
    public const ACCESS = 'access';

    public const REFRESH = 'refresh';

    public function __construct(
        private string $id,
        private string $grantId,
        private string $kind,
        private string $tokenHash,
        private \DateTimeImmutable $expiresAt,
        private \DateTimeImmutable $createdAt,
        /** When a refresh token was exchanged for the next one. */
        private ?\DateTimeImmutable $usedAt = null,
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getGrantId(): string
    {
        return $this->grantId;
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUsedAt(): ?\DateTimeImmutable
    {
        return $this->usedAt;
    }
}
