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
    /** Whether the act is under way as this account on this site. False also when that cannot be read. */
    public function isLive(string $actId, string $accountId, string $tenantId, \DateTimeImmutable $now): bool;

    /**
     * Put on the act's record what is about to be done under it. It throws when it cannot, and the
     * request is refused: nothing is done in a user's name without a record.
     */
    public function record(string $actId, string $action, \DateTimeImmutable $now): void;
}
