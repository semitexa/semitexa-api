<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;

/** The authorization codes issued on each site, kept by their SHA-256. */
interface OAuthAuthorizationCodeRepositoryInterface
{
    public function save(OAuthAuthorizationCode $code): void;

    /**
     * Marks this site's code with $codeHash redeemed at $now and returns it, when it was neither
     * redeemed nor expired. One statement: of two requests racing with the same code, one gets it.
     */
    public function claim(string $codeHash, string $tenantId, \DateTimeImmutable $now): ?OAuthAuthorizationCode;

    /** This site's code with $codeHash, redeemed or not; another site's finds nothing. */
    public function findByHash(string $codeHash, string $tenantId): ?OAuthAuthorizationCode;

    /** Removes every code of the account, on any site; waits for one being redeemed. */
    public function removeAllOf(string $accountId): void;

    /** Removes codes that expired before $before; returns how many. */
    public function purgeExpired(\DateTimeImmutable $before): int;
}
