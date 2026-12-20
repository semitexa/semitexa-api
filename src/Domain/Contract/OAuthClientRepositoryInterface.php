<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

use Semitexa\Api\Domain\Model\OAuthClient;

/** The OAuth clients registered on each site. */
interface OAuthClientRepositoryInterface
{
    public function save(OAuthClient $client): void;

    /** A client of this site; another site's client id finds nothing. */
    public function findForTenant(string $clientId, string $tenantId): ?OAuthClient;

    public function countForTenant(string $tenantId): int;

    /** Records that this site's client was used at $at: a used client is never purged as unused. */
    public function markUsed(string $clientId, string $tenantId, \DateTimeImmutable $at): void;

    /** Removes this site's clients never used and registered before $before; returns how many. */
    public function purgeUnusedForTenant(string $tenantId, \DateTimeImmutable $before): int;

    /**
     * Removes this site's oldest client never used and registered before $before; false when
     * there is none (or each one tried was taken by another request first).
     */
    public function evictOldestUnusedForTenant(string $tenantId, \DateTimeImmutable $before): bool;

    /**
     * Runs $work as one unit: what it writes through this repository lands together, or, when it
     * throws, none of it does, and the exception is thrown on.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomically(callable $work): mixed;
}
