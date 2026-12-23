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

    /** @return list<OAuthGrant> the account's standing grants, the newest first */
    public function findStandingOf(string $accountId): array;

    /** @param OAuthToken::ACCESS|OAuthToken::REFRESH $kind */
    public function findToken(string $tokenHash, string $kind): ?OAuthToken;

    /** Marks a live, unused refresh token used; of two requests with it, one is told true. */
    public function claimRefresh(string $tokenHash, \DateTimeImmutable $now): bool;

    public function markUsed(string $grantId, \DateTimeImmutable $at): void;

    /** False when it was revoked already, or is not there. */
    public function revoke(string $grantId, \DateTimeImmutable $at): bool;

    /**
     * Deletes tokens expired before $expiredBefore, and grants not used since $idleSince. A spent
     * refresh token stays until it expired before $idleSince: a copy of it still ends the grant.
     */
    public function purge(\DateTimeImmutable $expiredBefore, \DateTimeImmutable $idleSince): void;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed;
}
