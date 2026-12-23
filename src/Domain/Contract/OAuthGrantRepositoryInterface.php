<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Api\Domain\Model\OAuthToken;

/** Grants and the tokens issued under them. */
interface OAuthGrantRepositoryInterface
{
    public function save(OAuthGrant $grant): void;

    public function saveToken(OAuthToken $token): void;

    public function find(string $grantId, string $tenantId): ?OAuthGrant;

    public function findByCode(string $codeHash): ?OAuthGrant;

    public function findByRefreshKey(string $refreshKeyHash, string $tenantId): ?OAuthGrant;

    /** @return list<OAuthGrant> the account's standing grants, the newest first */
    public function findStandingOf(string $accountId): array;

    /** @param OAuthToken::ACCESS|OAuthToken::REFRESH $kind */
    public function findToken(string $tokenHash, string $kind): ?OAuthToken;

    /** Marks a live, unused refresh token used; of two requests with it, one is told true. */
    public function claimRefresh(string $tokenHash, \DateTimeImmutable $now): bool;

    public function markUsed(string $grantId, \DateTimeImmutable $at): void;

    /** False when it was revoked already, or is not there. */
    public function revoke(string $grantId, \DateTimeImmutable $at): bool;

    /** Ends every standing grant of the account, one committed after the caller's transaction began included. */
    public function revokeAllOf(string $accountId, \DateTimeImmutable $at): void;

    /** Deletes tokens expired before $expiredBefore and grants not used since $idleSince. */
    public function purge(\DateTimeImmutable $expiredBefore, \DateTimeImmutable $idleSince): void;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed;
}
