<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

/**
 * Elects the one request that is a credential's first use: two requests that both read a
 * never-used credential would otherwise both report it (review, api#48). The claim is
 * released when the report could not be handed off, so a later request reports it again.
 */
interface MachineCredentialFirstUseClaimInterface
{
    /** True for exactly one caller: the credential had no first use and was not revoked. */
    public function claimFirstUse(string $credentialId, \DateTimeImmutable $at): bool;

    public function releaseFirstUse(string $credentialId): void;
}
