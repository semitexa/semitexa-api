<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Api\Domain\Contract\MachineCredentialOwnerStoreInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\UserDeleted;
use Semitexa\Core\Event\EventExecution;

/**
 * A deleted account's personal access tokens are revoked with it, in its transaction. The
 * auth handler already refuses a token whose account the provider cannot find; this makes
 * the rows say so too, for a list, an audit or a provider that would find a reused id.
 * No event per token: the account and its journal are gone (Fable's design, api#48).
 */
#[AsEventListener(event: UserDeleted::class, execution: EventExecution::Sync)]
final class RevokeDeletedAccountTokensListener
{
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $credentials;

    public function handle(UserDeleted $event): void
    {
        if ($event->userId !== '' && $this->credentials instanceof MachineCredentialOwnerStoreInterface) {
            $this->credentials->revokeAllOwnedBy($event->userId, new \DateTimeImmutable());
        }
    }
}
