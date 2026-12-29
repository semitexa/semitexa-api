<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\Credential;

use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Auth\MachineAuthHandler;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Application\Service\Uuid7;

/**
 * Issues, rotates and revokes machine credentials. The secret is 32 random
 * bytes, shown once in the returned token and stored only as an Argon2id hash
 * (bcrypt where PHP lacks Argon2), the algorithm MachineAuthHandler expects.
 */
#[AsService]
final class MachineCredentialIssuer
{
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $credentials;

    /** Optional: without it nothing is journaled, and issuing still works. */
    #[InjectAsReadonly(optional: true)]
    protected EventDispatcherInterface $events;

    /** The only scope a personal access token holds. */
    public const ACCOUNT_SCOPE = 'mcp';

    /** @param list<string> $scopes */
    public function issue(string $clientName, array $scopes, ?string $tenantId = null, ?\DateTimeImmutable $expiresAt = null): IssuedMachineCredential
    {
        $clientName = trim($clientName);
        if ($clientName === '') {
            throw new \InvalidArgumentException('A machine credential needs a client name.');
        }
        $scopes = array_values(array_unique(array_filter(array_map('trim', $scopes), static fn (string $s): bool => $s !== '')));
        if ($expiresAt !== null && $expiresAt <= new \DateTimeImmutable()) {
            throw new \InvalidArgumentException('A machine credential cannot expire in the past.');
        }

        $secret = self::secret();
        $credential = new MachineCredential(
            id: Uuid7::generate(),
            clientName: $clientName,
            secretHash: self::hash($secret),
            scopes: $scopes,
            tenantId: $tenantId,
            expiresAt: $expiresAt,
        );
        $this->credentials->save($credential);
        $this->issued($credential);

        return new IssuedMachineCredential($credential, $credential->getId() . ':' . $secret);
    }

    /**
     * A personal access token: it acts as $ownerUserId, on the one site $tenantId, and holds
     * only the `mcp` scope, whatever a caller would ask for. A token that would work on every
     * site, or as nobody in particular, is not one an account can hold.
     */
    public function issueForAccount(string $ownerUserId, string $tenantId, string $name, ?\DateTimeImmutable $expiresAt = null): IssuedMachineCredential
    {
        return $this->personal($ownerUserId, $tenantId, $name, $expiresAt, null);
    }

    /**
     * A token for an owner acting as $accountId: what issueForAccount() gives, but it works only
     * while the act does ({@see \Semitexa\Api\Domain\Contract\ActAccessInterface}) and never past
     * $endsAt, and what it asks for goes on the act's record. No event tells of it: the account's
     * journal would say the account made a token.
     */
    public function issueForAct(string $actId, string $accountId, string $tenantId, string $name, \DateTimeImmutable $endsAt): IssuedMachineCredential
    {
        return $this->personal($accountId, $tenantId, $name, $endsAt, $actId);
    }

    private function personal(string $ownerUserId, string $tenantId, string $name, ?\DateTimeImmutable $expiresAt, ?string $actId): IssuedMachineCredential
    {
        $ownerUserId = trim($ownerUserId);
        $tenantId = trim($tenantId);
        $name = trim($name);
        if ($ownerUserId === '' || $tenantId === '') {
            throw new \InvalidArgumentException('A personal access token needs an account and the site it works on.');
        }
        if ($name === '') {
            throw new \InvalidArgumentException('A personal access token needs a name.');
        }
        if ($expiresAt !== null && $expiresAt <= new \DateTimeImmutable()) {
            throw new \InvalidArgumentException('A machine credential cannot expire in the past.');
        }

        $secret = self::secret();
        $credential = new MachineCredential(
            id: Uuid7::generate(),
            clientName: $name,
            secretHash: $actId === null ? MachineCredential::ACCOUNT_HASH_MARK . self::hash($secret) : MachineCredential::hashForAct($actId, self::hash($secret)),
            scopes: [self::ACCOUNT_SCOPE],
            tenantId: $tenantId,
            expiresAt: $expiresAt,
            ownerUserId: $ownerUserId,
        );
        $this->credentials->save($credential);
        $this->issued($credential);

        return new IssuedMachineCredential($credential, $credential->getId() . ':' . $secret);
    }

    /**
     * A new secret for the same credential; the old one stops working at once. Not for a
     * personal access token: its account revokes it and issues a new one, which the account's
     * journal records, instead of a secret changing under the same id unseen.
     */
    public function rotate(MachineCredential $credential): IssuedMachineCredential
    {
        if ($credential->getOwnerUserId() !== null) {
            throw new \InvalidArgumentException('A personal access token is not rotated: revoke it and issue a new one.');
        }
        $secret = self::secret();
        $rotated = $credential->rotateSecretHash(self::hash($secret));
        $this->credentials->update($rotated);

        return new IssuedMachineCredential($rotated, $rotated->getId() . ':' . $secret);
    }

    public function revoke(MachineCredential $credential): MachineCredential
    {
        $revoked = $credential->revoke();
        $this->credentials->update($revoked);
        $this->reportRevoked($revoked);

        return $revoked;
    }

    /**
     * An account revoking one of its own tokens. Null when $credentialId is no token of
     * $ownerUserId: another account's token and one that does not exist look the same.
     */
    public function revokeForAccount(string $credentialId, string $ownerUserId): ?MachineCredential
    {
        $credential = MachineAuthHandler::canBeAnId($credentialId) ? $this->credentials->findById($credentialId) : null;
        if ($credential === null || !$credential->isOwnedBy($ownerUserId)) {
            return null;
        }

        if ($credential->isRevoked()) {
            // Revoking again reports it again: a report lost after the revoke was saved has a
            // way back, and the account's journal keeps one entry per token (review, api#48).
            $this->reportRevoked($credential);

            return $credential;
        }

        return $this->revoke($credential);
    }

    private function issued(MachineCredential $credential): void
    {
        $this->notify($credential, new MachineCredentialIssued($credential->getId(), $credential->getOwnerUserId(), $credential->getTenantId(), $credential->getClientName()));
    }

    /** Only for a token that has ended: by itself, or together with the others of its account. */
    public function reportRevoked(MachineCredential $credential): void
    {
        $this->notify($credential, new MachineCredentialRevoked($credential->getId(), $credential->getOwnerUserId(), $credential->getTenantId(), $credential->getClientName()));
    }

    /**
     * A listener that fails never undoes the change it was told about: the token was saved
     * and is shown once, the revoke holds (review, api#48). The failure is logged.
     */
    private function notify(MachineCredential $credential, object $event): void
    {
        if (!isset($this->events) || $credential->getActId() !== null) {
            return;
        }
        try {
            $this->events->dispatch($event);
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('api', 'A machine credential event could not be handed off.', ['event' => $event::class, 'error' => $e->getMessage()]);
        }
    }

    private static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(#[\SensitiveParameter] string $secret): string
    {
        return password_hash($secret, \defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }
}
