<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Api\Domain\Contract\ActAccessInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialFirstUseClaimInterface;
use Semitexa\Api\Domain\Contract\MachineCredentialRepositoryInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Api\Domain\Contract\MachineCredentialUsageRecorderInterface;
use Semitexa\Auth\Attribute\AsAuthHandler;
use Semitexa\Auth\Domain\Contract\AuthHandlerInterface;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Auth\Event\MachineCredentialFirstUsed;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * Authentication handler for machine-to-machine (M2M) API credentials.
 *
 * Integrates into the existing AuthBootstrapper discovery mechanism via
 * #[AsAuthHandler] — no second bootstrap runtime is introduced.  The handler
 * runs alongside user-session handlers in first_match order (or whichever
 * strategy is configured); lower priority values run first.
 *
 * Token format: "Bearer {credentialId}:{rawSecret}" in the Authorization header.
 *
 * The handler is intentionally low-priority (50) so that user session handlers
 * (typically priority 0) run first.  A request authenticated as a user bypasses
 * machine auth entirely.
 *
 * Security notes:
 * - Secret comparison is performed via MachineCredential::verifySecret(), which
 *   delegates to password_verify() — constant-time by design.
 * - Revoked and expired credentials are rejected even when the secret is correct.
 * - Usage is recorded (lastUsedAt + requestCount) on every successful auth;
 *   the repository implementation decides whether to flush synchronously or defer.
 */
#[AsAuthHandler(priority: 50)]
final class MachineAuthHandler implements AuthHandlerInterface
{
    #[InjectAsReadonly]
    protected MachineCredentialRepositoryInterface $credentials;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /**
     * The accounts personal access tokens act as. Optional: semitexa/auth binds no provider
     * (platform-user does), and without one such a token never authenticates (Fable).
     */
    #[InjectAsReadonly(optional: true)]
    protected UserProviderInterface $users;

    /** Optional: without it a token issued for an act (an owner acting as a user) never authenticates. */
    #[InjectAsReadonly(optional: true)]
    protected ActAccessInterface $acts;

    /** Optional: journals a token's first use. */
    #[InjectAsReadonly(optional: true)]
    protected EventDispatcherInterface $events;

    #[WorkerState('A throwaway hash of a random secret; the same for every request by design.')]
    private static ?string $dummyHash = null;

    public function handle(object $payload): ?AuthResult
    {
        if (!isset($this->credentials)) {
            // Repository not installed; skip gracefully.
            return null;
        }

        $token = $this->extractToken($payload);
        if ($token === null) {
            return null;
        }

        [$credentialId, $rawSecret] = $token;

        $credential = $this->credentials->findById($credentialId);
        $now = new \DateTimeImmutable();
        if ($credential === null || $credential->isRevoked() || $credential->isExpired($now)) {
            // Pay the same hashing cost as a live credential with a wrong
            // secret: returning in microseconds here while a real check takes
            // a full password_verify() let a caller learn, from latency alone,
            // which credential ids exist and which are active.
            password_verify($rawSecret, self::dummyHash());
        }

        if ($credential === null) {
            // No credential with this ID — let the next handler try.
            return null;
        }

        if ($credential->isRevoked()) {
            return AuthResult::failed('Machine credential has been revoked.');
        }

        if ($credential->isExpired($now)) {
            return AuthResult::failed('Machine credential has expired.');
        }

        if (!$credential->verifySecret($rawSecret)) {
            return AuthResult::failed('Invalid machine credential secret.');
        }

        // A bearer token is not bound to a host the way a session cookie is:
        // without this, a credential issued for one tenant authenticated on
        // every other tenant's API, inside that tenant's data scope. Only a null
        // tenant means platform-wide; an empty one is a broken binding and never matches.
        $boundTo = $credential->getTenantId();
        if ($boundTo !== null && $boundTo !== $this->requestTenantId()) {
            return AuthResult::failed('Machine credential is not valid for this tenant.');
        }

        // A personal access token is its account, no more: a disabled or deleted account,
        // one the provider cannot find, or one of another site, ends what it can do at once.
        $owner = $credential->getOwnerUserId();
        if ($owner !== null && ($reason = $this->whyTheOwnerCannotAct($owner, $boundTo)) !== null) {
            return AuthResult::failed($reason);
        }

        $act = $credential->getActId();
        if ($act !== null && ($reason = $this->whyTheActDoesNotAllow($act, (string) $owner, (string) $boundTo, $payload, $now)) !== null) {
            return AuthResult::failed($reason);
        }

        $firstUse = $credential->getFirstUsedAt() === null;

        // Only the audit columns: writing the whole row read before the
        // password check could put back a revoke or rotation made meanwhile.
        if ($this->credentials instanceof MachineCredentialUsageRecorderInterface) {
            $this->credentials->recordUsage($credential->getId(), $now);
            $credential = $credential->recordUsage($now);
        } else {
            $credential = $credential->recordUsage($now);
            $this->credentials->update($credential);
        }

        if ($firstUse && $act === null) {
            $this->reportFirstUse($credential, $now);
        }

        // Service-domain success — the runtime auth gate uses the subject type
        // to refuse service tokens on user-protected routes and vice versa.
        return AuthResult::successAsService(new MachinePrincipal($credential));
    }

    /**
     * The first use, reported by the one request that claims it (review, api#48). A report
     * that could not be handed off releases the claim, so the next request reports it again;
     * the request itself still succeeds: the journal is evidence, not the gate.
     */
    private function reportFirstUse(MachineCredential $credential, \DateTimeImmutable $now): void
    {
        if (!isset($this->events) || !$this->credentials instanceof MachineCredentialFirstUseClaimInterface
            || !$this->credentials->claimFirstUse($credential->getId(), $now)) {
            return;
        }
        try {
            $this->events->dispatch(new MachineCredentialFirstUsed($credential->getId(), $credential->getOwnerUserId(), $credential->getTenantId(), $credential->getClientName()));
        } catch (\Throwable $e) {
            $this->credentials->releaseFirstUse($credential->getId());
            StaticLoggerBridge::error('api', 'A machine credential\'s first use could not be reported; the next request reports it again.', ['credential' => $credential->getId(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * Why the account a personal access token acts as cannot act now; null when it can.
     * Fails closed: no user provider, no account, no site bound, or an account that does
     * not say which site it belongs to.
     */
    private function whyTheOwnerCannotAct(string $owner, ?string $boundTo): ?string
    {
        if ($boundTo === null || !isset($this->users)) {
            return 'Personal access token cannot be checked against its account.';
        }
        $account = $this->users->findById($owner);
        if ($account === null) {
            return 'The account of this personal access token is no longer active.';
        }
        $site = method_exists($account, 'getTenantId') ? $account->getTenantId() : null;
        if (!is_string($site) || $site !== $boundTo) {
            return 'Personal access token is not valid for this account.';
        }

        return null;
    }

    /** Why a token issued for an act cannot be used now; null once the act is live and this request is on its record. */
    private function whyTheActDoesNotAllow(string $actId, string $account, string $site, object $payload, \DateTimeImmutable $now): ?string
    {
        if (!isset($this->acts)) {
            return 'The sign-in this token was issued for has ended.';
        }
        $request = self::request($payload);
        try {
            $admitted = $this->acts->admit($actId, $account, $site, $request === null ? 'token' : $request->getMethod() . ' ' . $request->getPath(), $now);
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('api', 'A request made while acting as a user could not be recorded and was refused.', ['act' => $actId, 'error' => $e->getMessage()]);

            return 'This request could not be recorded.';
        }

        return $admitted ? null : 'The sign-in this token was issued for has ended.';
    }

    /**
     * A hash of the algorithm and default cost machine secrets are stored with
     * (Argon2id, see MachineCredential), so verifying against it costs what a
     * real wrong-secret check costs. PASSWORD_DEFAULT is bcrypt: a different
     * price, and the difference itself would be the signal.
     */
    private static function dummyHash(): string
    {
        return self::$dummyHash ??= password_hash(
            bin2hex(random_bytes(16)),
            \defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT,
        );
    }

    /** The tenant this request resolved to, "default" on a single-tenant install. */
    private function requestTenantId(): string
    {
        return TenantContextAccess::tenantIdOrDefault(
            isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null,
        );
    }

    /**
     * AuthBootstrapper passes the payload object, not the raw Request: read the active one from
     * CurrentRequestStore, or from a legacy payload that carries its own.
     */
    private static function request(object $payload): ?Request
    {
        $request = method_exists($payload, 'getHttpRequest') ? $payload->getHttpRequest() : null;

        return $request instanceof Request ? $request : \Semitexa\Core\Lifecycle\CurrentRequestStore::get();
    }

    /**
     * Extract credentialId and rawSecret from the Authorization header.
     * Expects format: "Bearer {id}:{secret}"
     *
     * Returns null when the header is absent or malformed — signals this handler
     * to skip rather than fail the request.
     *
     * @return array{0: string, 1: string}|null
     */
    private function extractToken(object $payload): ?array
    {
        $request = self::request($payload);
        if ($request === null) {
            return null;
        }

        $authHeader = $request->getHeader('Authorization');
        if ($authHeader === null || !str_starts_with($authHeader, 'Bearer ')) {
            return null;
        }

        $rawToken = substr($authHeader, 7);
        $colonPos = strpos($rawToken, ':');
        if ($colonPos === false || $colonPos === 0 || $colonPos === strlen($rawToken) - 1) {
            return null;
        }

        $id = substr($rawToken, 0, $colonPos);
        if (!self::canBeAnId($id)) {
            return null;
        }

        return [$id, substr($rawToken, $colonPos + 1)];
    }

    /**
     * The ORM reads a 36-character id with a dash as a UUID and converts it,
     * so a malformed one (`zzzzzzzz-zzzz-…`) threw a TypeError from the
     * lookup and every page answered 500. Such an id names no credential.
     */
    public static function canBeAnId(string $id): bool
    {
        return !(strlen($id) === 36 && str_contains($id, '-'))
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }
}
