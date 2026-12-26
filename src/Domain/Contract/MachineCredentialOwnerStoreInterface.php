<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

use Semitexa\Api\Domain\Model\MachineCredential;

/**
 * An account's personal access tokens: the list its owner manages, and the revoke of all of
 * them when the account is deleted or switched off, or its password is reset. Its own interface,
 * so the repositories and fakes that implement MachineCredentialRepositoryInterface keep working;
 * a store without it is taken for one that holds no personal tokens, and is asked to end none.
 */
interface MachineCredentialOwnerStoreInterface
{
    /**
     * The account's tokens, revoked ones included, the newest first.
     *
     * @return list<MachineCredential>
     */
    public function findOwnedBy(string $ownerUserId): array;

    /** Revokes every token of the account not revoked yet; how many it revoked. */
    public function revokeAllOwnedBy(string $ownerUserId, \DateTimeImmutable $at): int;
}
