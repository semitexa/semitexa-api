<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

/**
 * Whether an owner may still act as a user, asked at each use of a token issued for that act
 * ({@see \Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer::issueForAct()}).
 * Bound by the package that keeps the acts; without a binding such a token never authenticates.
 */
interface ActAccessInterface
{
    /**
     * Lets one request through, by putting $action on the record of the act while it is under way
     * as this account on this site: the write itself finds the act live, so none is recorded, or
     * let through, after its end. False when the act is not live, and when that cannot be read or
     * written: nothing is done in a user's name without a record. It may throw for the latter.
     */
    public function admit(string $actId, string $accountId, string $tenantId, string $action, \DateTimeImmutable $now): bool;
}
