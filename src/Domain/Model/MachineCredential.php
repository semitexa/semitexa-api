<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Model;


/**
 * Domain entity representing a machine (M2M) API credential.
 *
 * A MachineCredential is created once and associated with a named client
 * (e.g. an integration partner, CI system, or service account).  The raw
 * secret is presented only at creation time; only the hash is persisted.
 *
 * Scope semantics:
 * - Scopes are free-form strings.  Convention: 'resource:action', e.g. 'orders:read'.
 * - An empty scopes array means the credential has no access.
 * - Packages that need scope enforcement should inject MachineCredentialRepositoryInterface
 *   and check $credential->hasScope('orders:read').
 *
 * Audit fields:
 * - $lastUsedAt and $requestCount are updated by the auth handler on every
 *   successful authentication.  Write them via the setter; never mutate directly.
 */
final readonly class MachineCredential
{
    /**
     * Prefixed to a personal access token's hash. A release that predates owners reads such a
     * row as an ordinary service credential and would let it act beyond its account; with the
     * mark, password_verify() never matches there, so an old reader refuses it (review, api#48).
     */
    public const ACCOUNT_HASH_MARK = 'acct$';

    /**
     * Prefixed, as `act$<act id>$`, to the hash of a token issued while an owner acts as the
     * account. The act is part of what the secret is verified by, so the token cannot lose it
     * and live on as the account's own, and a release that knows no acts refuses it.
     */
    private const ACT_HASH_PATTERN = '/^act\$([0-9a-z-]{1,64})\$/D';

    private int $requestCount;

    /**
     * @param list<string> $scopes       Scopes granted to this credential
     * @param string|null  $tenantId     Optional tenant association (null = global)
     * @param string       $secretHash   Argon2id hash of the raw secret (never the secret itself)
     */
    public function __construct(
        private readonly string $id,
        private readonly string $clientName,
        private readonly string $secretHash,
        private readonly array $scopes = [],
        private readonly ?string $tenantId = null,
        private readonly \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
        private readonly ?\DateTimeImmutable $lastUsedAt = null,
        int $requestCount = 0,
        private readonly ?\DateTimeImmutable $rotatedAt = null,
        private readonly ?\DateTimeImmutable $revokedAt = null,
        /** After this the credential no longer authenticates; null = no expiry. */
        private readonly ?\DateTimeImmutable $expiresAt = null,
        /**
         * The account this credential acts as (a personal access token); null for a
         * service credential that acts as nobody. Its rows are that account's.
         */
        private readonly ?string $ownerUserId = null,
        /** When it first authenticated, claimed once (see MachineCredentialFirstUseClaimInterface). */
        private readonly ?\DateTimeImmutable $firstUsedAt = null,
    ) {
        $this->requestCount = max(0, $requestCount);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    public function getSecretHash(): string
    {
        return $this->secretHash;
    }

    /** @return list<string> */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function getTenantId(): ?string
    {
        return $this->tenantId;
    }

    public function isRevoked(): bool
    {
        return $this->revokedAt !== null;
    }

    public function isActive(?\DateTimeImmutable $now = null): bool
    {
        return $this->revokedAt === null && !$this->isExpired($now);
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        return $this->expiresAt !== null && $this->expiresAt <= ($now ?? new \DateTimeImmutable());
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getRequestCount(): int
    {
        return $this->requestCount;
    }

    public function getRotatedAt(): ?\DateTimeImmutable
    {
        return $this->rotatedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function getFirstUsedAt(): ?\DateTimeImmutable
    {
        return $this->firstUsedAt;
    }

    public function getOwnerUserId(): ?string
    {
        return $this->ownerUserId;
    }

    /** The act this token was issued for and ends with; null for every other credential. */
    public function getActId(): ?string
    {
        return preg_match(self::ACT_HASH_PATTERN, $this->secretHash, $m) === 1 ? $m[1] : null;
    }

    /** How the hash of a token issued for $actId is stored. */
    public static function hashForAct(string $actId, string $hash): string
    {
        $marked = 'act$' . $actId . '$' . $hash;
        if (preg_match(self::ACT_HASH_PATTERN, $marked, $m) !== 1 || $m[1] !== $actId) {
            throw new \InvalidArgumentException('Not an act id.');
        }

        return $marked;
    }

    /** Whether this is a personal access token of $userId (never true for a blank id). */
    public function isOwnedBy(string $userId): bool
    {
        return $this->ownerUserId !== null && trim($userId) !== '' && hash_equals($this->ownerUserId, $userId);
    }

    // --- Mutation ---

    public function revoke(?\DateTimeImmutable $revokedAt = null): self
    {
        return new self(
            id: $this->id,
            clientName: $this->clientName,
            secretHash: $this->secretHash,
            scopes: $this->scopes,
            tenantId: $this->tenantId,
            createdAt: $this->createdAt,
            lastUsedAt: $this->lastUsedAt,
            requestCount: $this->requestCount,
            rotatedAt: $this->rotatedAt,
            revokedAt: $revokedAt ?? new \DateTimeImmutable(),
            expiresAt: $this->expiresAt,
            ownerUserId: $this->ownerUserId,
            firstUsedAt: $this->firstUsedAt,
        );
    }

    /**
     * Rotate the secret hash.  Call only after generating and presenting the new
     * raw secret to the caller exactly once.
     */
    public function rotateSecretHash(string $newHash, ?\DateTimeImmutable $rotatedAt = null): self
    {
        return new self(
            id: $this->id,
            clientName: $this->clientName,
            secretHash: $newHash,
            scopes: $this->scopes,
            tenantId: $this->tenantId,
            createdAt: $this->createdAt,
            lastUsedAt: $this->lastUsedAt,
            requestCount: $this->requestCount,
            rotatedAt: $rotatedAt ?? new \DateTimeImmutable(),
            revokedAt: $this->revokedAt,
            expiresAt: $this->expiresAt,
            ownerUserId: $this->ownerUserId,
            firstUsedAt: $this->firstUsedAt,
        );
    }

    /**
     * Update audit fields after a successful authentication.
     * The auth handler calls this; the repository is responsible for persisting it.
     */
    public function recordUsage(\DateTimeImmutable $at): self
    {
        return new self(
            id: $this->id,
            clientName: $this->clientName,
            secretHash: $this->secretHash,
            scopes: $this->scopes,
            tenantId: $this->tenantId,
            createdAt: $this->createdAt,
            lastUsedAt: $at,
            requestCount: $this->requestCount + 1,
            rotatedAt: $this->rotatedAt,
            revokedAt: $this->revokedAt,
            expiresAt: $this->expiresAt,
            ownerUserId: $this->ownerUserId,
            firstUsedAt: $this->firstUsedAt,
        );
    }

    /**
     * Verify a raw secret against the stored hash.
     * Uses constant-time comparison to prevent timing attacks.
     */
    public function verifySecret(#[\SensitiveParameter] string $rawSecret): bool
    {
        // A personal token's hash carries the mark, and only a personal token's does: an owner
        // written onto a service row, or a marked hash without an owner, verifies nothing.
        $mark = match (true) {
            str_starts_with($this->secretHash, self::ACCOUNT_HASH_MARK) => self::ACCOUNT_HASH_MARK,
            $this->getActId() !== null => self::hashForAct($this->getActId(), ''),
            default => '',
        };
        $marked = $mark !== '';
        $hash = substr($this->secretHash, strlen($mark));
        $verified = password_verify($rawSecret, $hash);

        return $verified && $marked === ($this->ownerUserId !== null);
    }
}
