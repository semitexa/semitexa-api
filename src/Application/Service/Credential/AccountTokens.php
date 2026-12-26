<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;

/**
 * Everything that acts as an account from outside: its personal access tokens and the applications
 * it let in by OAuth. Ending them is for good, whatever becomes of the account afterwards. Each one
 * that ended is reported by itself, so the account's journal names it.
 */
#[AsService]
final class AccountTokens
{
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $credentials;

    #[InjectAsReadonly]
    protected MachineCredentialIssuer $issuer;

    #[InjectAsReadonly]
    protected OAuthTokens $oauth;

    /** Each kind is ended whether or not the other could be; what could not be is thrown. */
    public function endAllOf(string $accountId, \DateTimeImmutable $now): void
    {
        if ($accountId === '') {
            return;
        }
        try {
            if ($this->credentials instanceof MachineCredentialOwnerStoreInterface) {
                $this->endPersonal($accountId, $this->credentials, $now);
            }
        } finally {
            $this->oauth->revokeAllOf($accountId, $now);
        }
    }

    private function endPersonal(string $accountId, MachineCredentialOwnerStoreInterface $credentials, \DateTimeImmutable $now): void
    {
        $tokens = [];
        try {
            $tokens = $credentials->findOwnedBy($accountId);
        } finally {
            // Also when they cannot be listed: one statement ends them all, and then each is reported.
            $credentials->revokeAllOwnedBy($accountId, $now);
            foreach ($tokens as $token) {
                if (!$token->isRevoked()) {
                    $this->issuer->reportRevoked($token);
                }
            }
        }
    }
}
