<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserPasswordReset;
use Semitexa\Core\Event\EventExecution;

/**
 * A reset password ends the account's personal access tokens and OAuth grants: a reset follows a lost or leaked
 * password, and a token set up with the old one must not outlive it (Fable review, os#61).
 * Unlike a deletion the account is still there, and its journal says which tokens the reset ended.
 */
#[AsEventListener(event: UserPasswordReset::class, execution: EventExecution::Sync)]
final class RevokeResetAccountTokensListener
{
    #[InjectAsReadonly]
    protected AccountTokens $tokens;

    public function handle(UserPasswordReset $event): void
    {
        $this->tokens->endAllOf($event->userId, new \DateTimeImmutable());
    }
}
