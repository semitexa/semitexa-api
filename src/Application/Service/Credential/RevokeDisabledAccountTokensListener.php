<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDisabled;
use Semitexa\Core\Event\EventExecution;

/**
 * An account that is switched off loses its personal access tokens and OAuth grants for good. While
 * it is off the auth handlers refuse them by its status alone; one not revoked would work again as
 * soon as the account is let in. A failure is thrown on to whoever switches it off or lets it in.
 */
#[AsEventListener(event: UserDisabled::class, execution: EventExecution::Sync)]
final class RevokeDisabledAccountTokensListener
{
    #[InjectAsReadonly]
    protected AccountTokens $tokens;

    public function handle(UserDisabled $event): void
    {
        $this->tokens->endAllOf($event->userId, new \DateTimeImmutable());
    }
}
