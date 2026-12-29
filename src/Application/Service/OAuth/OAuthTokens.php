<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Api\Domain\Model\OAuthToken;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Orm\Application\Service\Uuid7;

/**
 * Turns a redeemed code into a grant with an access and a refresh token, renews them, and ends them.
 *
 * A refresh token is used once. The same one again within REPLAY_SECONDS is a client that lost the
 * answer and gets another pair; later it is a copy in other hands, and the whole grant is revoked,
 * as it is when its code comes a second time (OAuth 2.1 §4.1.3, §4.3.1). Every refresh token of a
 * grant starts with the grant's own random key, so a copy is known for one after its row is gone.
 */
#[AsService]
final class OAuthTokens
{
    /** What an access token starts with. No ":" follows, so MachineAuthHandler passes it by. */
    public const ACCESS_PREFIX = 'smx_oat_';

    public const ACCESS_SECONDS = 3600;

    private const REFRESH_PREFIX = 'smx_ort_';

    private const REFRESH_SECONDS = 30 * 86400;

    private const REPLAY_SECONDS = 30;

    #[InjectAsReadonly]
    protected OAuthAuthorizationCodes $codes;

    #[InjectAsReadonly]
    protected OAuthAuthorizationCodeRepositoryInterface $codeRows;

    #[InjectAsReadonly]
    protected OAuthGrantRepositoryInterface $grants;

    /** Optional: without it nothing is journaled. */
    #[InjectAsReadonly(optional: true)]
    protected EventDispatcherInterface $events;

    /** @throws OAuthTokenRefused */
    public function fromCode(#[\SensitiveParameter] string $code, OAuthClient $client, string $redirectUri, string $resource, #[\SensitiveParameter] string $verifier, \DateTimeImmutable $now): IssuedOAuthTokens
    {
        $this->codeRows->purgeExpired($now->modify('-1 day'));
        // Every token of a grant left unused this long has expired.
        $this->grants->purge($now->modify('-1 day'), $now->modify('-' . (self::REFRESH_SECONDS + 86400) . ' seconds'));
        $key = self::random();
        // One transaction: a failed write leaves the code to be tried again, and whoever ends the
        // account's grants waits for the code this holds, then finds the grant (revokeAllOf()).
        $answer = $this->grants->atomically(function () use ($code, $client, $redirectUri, $resource, $verifier, $key, $now): array|OAuthCodeRefused {
            try {
                $redeemed = $this->codes->redeem($code, $client->getId(), $redirectUri, $resource, $verifier, $client->getTenantId(), $now);
            } catch (OAuthCodeRefused $e) {
                // Returned, not thrown: a code shown with the wrong binding stays spent.
                return $e;
            }
            $grant = self::grant($redeemed, $key, (string) $client->getClientName());
            $this->grants->save($grant);

            return [$grant, $this->issue($grant, $key, $now)];
        });
        if ($answer instanceof OAuthCodeRefused) {
            // The grant keeps the code's hash after the code itself is cleared away.
            $grant = $this->grants->findByCode(hash('sha256', $code));
            if ($grant !== null && $grant->getTenantId() === $client->getTenantId()) {
                $this->revoke($grant, $now);
            }

            throw new OAuthTokenRefused($answer->error, $answer->getMessage());
        }
        [$grant, $issued] = $answer;
        $this->notify(new MachineCredentialIssued($grant->getId(), $grant->getAccountId(), $grant->getTenantId(), $grant->getClientName()));

        return $issued;
    }

    /**
     * @param string $issuer the site's address: a grant made while it had another opens nothing here
     * @param ?string $resource what the client asks for, when it says: the grant's own, or refused
     *
     * @throws OAuthTokenRefused
     */
    public function refresh(#[\SensitiveParameter] string $refreshToken, string $clientId, string $tenantId, string $issuer, ?string $resource, \DateTimeImmutable $now): IssuedOAuthTokens
    {
        $key = self::refreshKey($refreshToken);
        $grant = $key === null ? null : $this->grants->findByRefreshKey(hash('sha256', $key), $tenantId);
        $token = $grant === null ? null : $this->grants->findToken(hash('sha256', $refreshToken), OAuthToken::REFRESH);
        // Another client's or site's token looks like one that is not there, and is not spent.
        if ($key === null || $grant === null || $grant->isRevoked() || !hash_equals($grant->getClientId(), $clientId)
            || ($token !== null && $token->getUsedAt() === null && $token->getExpiresAt() <= $now)) {
            throw new OAuthTokenRefused('invalid_grant', 'The refresh token is not valid.');
        }
        if (!str_starts_with($grant->getResource(), $issuer . '/')) {
            throw new OAuthTokenRefused('invalid_grant', 'The application was connected at another address of this site; it has to be connected again.');
        }
        if ($resource !== null && $resource !== $grant->getResource()) {
            throw new OAuthTokenRefused('invalid_target', 'resource must be ' . $grant->getResource() . '.');
        }
        // Cleared away long ago, or made up by someone who holds the grant's key: a copy either way.
        $issued = $token === null ? null : $this->grants->atomically(function () use ($token, $grant, $key, $now): ?IssuedOAuthTokens {
            if (!$this->grants->claimRefresh($token->getTokenHash(), $now)) {
                $usedAt = $this->grants->findToken($token->getTokenHash(), OAuthToken::REFRESH)?->getUsedAt();
                if ($usedAt === null || $now->getTimestamp() - $usedAt->getTimestamp() > self::REPLAY_SECONDS) {
                    return null;
                }
            }
            $this->grants->markUsed($grant->getId(), $now);

            return $this->issue($grant, $key, $now);
        });
        if ($issued === null) {
            $this->revoke($grant, $now);

            throw new OAuthTokenRefused('invalid_grant', 'The refresh token was already used; the application has to be connected again.');
        }

        return $issued;
    }

    /** The standing grant an access token works under at $resource; null when it opens nothing there. */
    public function accessTo(#[\SensitiveParameter] string $accessToken, string $tenantId, string $resource, \DateTimeImmutable $now): ?OAuthGrant
    {
        $token = $this->grants->findToken(hash('sha256', $accessToken), OAuthToken::ACCESS);
        if ($token === null || $token->getExpiresAt() <= $now) {
            return null;
        }
        $grant = $this->grants->find($token->getGrantId(), $tenantId);

        return $grant !== null && !$grant->isRevoked() && $grant->getResource() === $resource ? $grant : null;
    }

    /**
     * Ends the grant an access or a refresh token belongs to, when it is $clientId's on this site; any
     * other token changes nothing. A spent refresh token still does: its application is leaving.
     */
    public function revokeByToken(#[\SensitiveParameter] string $token, string $clientId, string $tenantId, \DateTimeImmutable $now): void
    {
        $hash = hash('sha256', $token);
        $row = $this->grants->findToken($hash, OAuthToken::ACCESS) ?? $this->grants->findToken($hash, OAuthToken::REFRESH);
        $grant = $row === null ? null : $this->grants->find($row->getGrantId(), $tenantId);
        if ($grant !== null && hash_equals($grant->getClientId(), $clientId)) {
            $this->revoke($grant, $now);
        }
    }

    public function revoke(OAuthGrant $grant, \DateTimeImmutable $now): void
    {
        if ($this->grants->revoke($grant->getId(), $now)) {
            $this->ended($grant);
        }
    }

    private function ended(OAuthGrant $grant): void
    {
        $this->notify(new MachineCredentialRevoked($grant->getId(), $grant->getAccountId(), $grant->getTenantId(), $grant->getClientName()));
    }

    /**
     * Ends every grant of an account: its password was reset, or it is deleted. Its codes go first:
     * one not redeemed yet grants nothing, and one being redeemed is waited for.
     */
    public function revokeAllOf(string $accountId, \DateTimeImmutable $now, bool $journal = true): void
    {
        $standing = [];
        try {
            $this->codeRows->removeAllOf($accountId);
        } finally {
            try {
                $standing = $journal ? $this->grants->findStandingOf($accountId) : [];
            } finally {
                // Whatever could not be done before: one statement ends them all, and then each is reported.
                $this->grants->revokeAllOf($accountId, $now);
                foreach ($standing as $grant) {
                    $this->ended($grant);
                }
            }
        }
    }

    private static function grant(OAuthAuthorizationCode $code, #[\SensitiveParameter] string $refreshKey, string $clientName): OAuthGrant
    {
        return new OAuthGrant(
            id: Uuid7::generate(),
            codeHash: $code->getCodeHash(),
            refreshKeyHash: hash('sha256', $refreshKey),
            tenantId: $code->getTenantId(),
            clientId: $code->getClientId(),
            clientName: $clientName !== '' ? $clientName : 'An application',
            accountId: $code->getAccountId(),
            resource: $code->getResource(),
            scope: $code->getScope(),
            // Of the person's yes: whatever ends all that the account allowed before a moment ends this too.
            createdAt: $code->getCreatedAt(),
        );
    }

    private function issue(OAuthGrant $grant, #[\SensitiveParameter] string $refreshKey, \DateTimeImmutable $now): IssuedOAuthTokens
    {
        return new IssuedOAuthTokens(
            $this->token($grant, OAuthToken::ACCESS, self::ACCESS_PREFIX, self::ACCESS_SECONDS, $now),
            $this->token($grant, OAuthToken::REFRESH, self::REFRESH_PREFIX . $refreshKey . '.', self::REFRESH_SECONDS, $now),
            $grant->getScope(),
        );
    }

    private function token(OAuthGrant $grant, string $kind, #[\SensitiveParameter] string $prefix, int $seconds, \DateTimeImmutable $now): string
    {
        $token = $prefix . self::random();
        // Counted on the timestamp, as a code's life is: wall time crosses clock changes.
        $expiresAt = (new \DateTimeImmutable('@' . ($now->getTimestamp() + $seconds)))->setTimezone($now->getTimezone());
        $this->grants->saveToken(new OAuthToken(Uuid7::generate(), $grant->getId(), $kind, hash('sha256', $token), $expiresAt, $now));

        return $token;
    }

    /** The grant's key a refresh token starts with; null for anything else. */
    private static function refreshKey(#[\SensitiveParameter] string $refreshToken): ?string
    {
        return preg_match('/\A' . self::REFRESH_PREFIX . '([\w-]{43})\.[\w-]{43}\z/', $refreshToken, $m) === 1 ? $m[1] : null;
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** A journal that fails undoes nothing: the grant is written, or ended, all the same. */
    private function notify(object $event): void
    {
        if (!isset($this->events)) {
            return;
        }
        try {
            $this->events->dispatch($event);
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('api', 'An OAuth grant event could not be handed off.', ['event' => $event::class, 'error' => $e->getMessage()]);
        }
    }
}
