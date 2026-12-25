<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventExecution;

/**
 * A reset password ends the account's personal access tokens and OAuth grants: a reset follows a lost or leaked
 * password, and a token set up with the old one must not outlive it (Fable review, os#61).
 * Unlike a deletion the account is still there, so each token is reported by itself, and the
 * account's journal says which tokens the reset ended.
 */
#[AsEventListener(event: UserPasswordReset::class, execution: EventExecution::Sync)]
final class RevokeResetAccountTokensListener
{
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $credentials;

    #[InjectAsReadonly]
    protected MachineCredentialIssuer $issuer;

    /** Unset where the listener is built by hand without it. */
    #[InjectAsReadonly]
    protected OAuthTokens $oauth;

    public function handle(UserPasswordReset $event): void
    {
        if ($event->userId === '') {
            return;
        }
        // Each kind is ended whether or not the other could be.
        try {
            if ($this->credentials instanceof MachineCredentialOwnerStoreInterface) {
                $this->endTokensOf($event->userId, $this->credentials);
            }
        } finally {
            if (isset($this->oauth)) {
                $this->oauth->revokeAllOf($event->userId, new \DateTimeImmutable());
            }
        }
    }

    private function endTokensOf(string $accountId, MachineCredentialOwnerStoreInterface $credentials): void
    {
        $tokens = [];
        try {
            $tokens = $credentials->findOwnedBy($accountId);
        } finally {
            // Also when they cannot be listed: one statement ends them all, and then each is reported.
            $credentials->revokeAllOwnedBy($accountId, new \DateTimeImmutable());
            foreach ($tokens as $token) {
                if (!$token->isRevoked()) {
                    $this->issuer->reportRevoked($token);
                }
            }
        }
    }
}
