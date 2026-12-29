<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Orm\Application\Service\Uuid7;

/**
 * Authorization codes: issued once a member consents, redeemed once by the token endpoint.
 *
 * A code is 256 random bits, handed out once and stored as its SHA-256 only. It lives a minute and
 * is redeemed by one atomic claim, so of two requests with the same code one gets it. The redeeming
 * request must repeat the client, the redirect URI and the resource, and prove the PKCE verifier;
 * a claimed code that fails any of these is spent all the same.
 */
#[AsService]
final class OAuthAuthorizationCodes
{
    public const LIFETIME_SECONDS = 60;

    #[InjectAsReadonly]
    protected OAuthAuthorizationCodeRepositoryInterface $codes;

    #[InjectAsReadonly]
    protected OAuthClientRepositoryInterface $clients;

    /** The code for the client's redirect, after $accountId consented to $request. */
    /**
     * @throws OAuthAuthorizeError when the client was removed since the request was checked
     */
    public function issue(OAuthAuthorizeRequest $request, string $accountId, \DateTimeImmutable $now): string
    {
        // Marked used first, then seen to be there: a used client is never purged, so once both hold
        // no registration's cleanup can remove it under the code (review, api#55). All three in one
        // transaction: an issuance that fails leaves the client unused, so its slot can still be
        // reclaimed (review 6429697404).
        return $this->clients->atomically(function () use ($request, $accountId, $now): string {
            $this->clients->markUsed($request->client->getId(), $request->tenantId, $now);
            if ($this->clients->findForTenant($request->client->getId(), $request->tenantId) === null) {
                throw OAuthAuthorizeError::onPage('This application is not registered on this site.');
            }
            $code = self::base64url(random_bytes(32));
            $this->codes->save(new OAuthAuthorizationCode(
                id: Uuid7::generate(),
                codeHash: hash('sha256', $code),
                tenantId: $request->tenantId,
                clientId: $request->client->getId(),
                accountId: $accountId,
                redirectUri: $request->redirectUri,
                codeChallenge: $request->codeChallenge,
                resource: $request->resource,
                scope: $request->scope,
                // Counted on the timestamp: a modify() on wall time crossing a fall-back
                // transition gave 3660 seconds (review 6430625843).
                expiresAt: (new \DateTimeImmutable('@' . ($now->getTimestamp() + self::LIFETIME_SECONDS)))->setTimezone($now->getTimezone()),
                createdAt: $now,
            ));

            return $code;
        });
    }

    /**
     * The code's grant, for a token request that repeats what it is bound to.
     *
     * @throws OAuthCodeRefused
     */
    public function redeem(#[\SensitiveParameter] string $code, string $clientId, string $redirectUri, string $resource, #[\SensitiveParameter] string $codeVerifier, string $tenantId, \DateTimeImmutable $now): OAuthAuthorizationCode
    {
        $hash = hash('sha256', $code);
        $claimed = $this->codes->claim($hash, $tenantId, $now);
        if ($claimed === null) {
            $known = $this->codes->findByHash($hash, $tenantId);
            if ($known !== null && $known->getRedeemedAt() !== null) {
                throw new OAuthCodeRefused('The authorization code was already used.', $known);
            }

            throw new OAuthCodeRefused($known === null ? 'Unknown authorization code.' : 'The authorization code expired.');
        }
        if (!hash_equals($claimed->getClientId(), $clientId)) {
            throw new OAuthCodeRefused('The authorization code was issued to another client.');
        }
        if (!hash_equals($claimed->getRedirectUri(), $redirectUri)) {
            throw new OAuthCodeRefused('redirect_uri does not match the authorization request.');
        }
        if (!hash_equals($claimed->getResource(), $resource)) {
            throw new OAuthCodeRefused('resource does not match the authorization request.');
        }
        if (!self::verifies($codeVerifier, $claimed->getCodeChallenge())) {
            throw new OAuthCodeRefused('code_verifier does not match the code challenge.');
        }

        return $claimed;
    }

    /** RFC 7636 §4.1 and §4.6: 43 to 128 unreserved characters whose S256 is the challenge. */
    public static function verifies(#[\SensitiveParameter] string $verifier, string $challenge): bool
    {
        return preg_match('/\A[A-Za-z0-9\-._~]{43,128}\z/', $verifier) === 1
            && hash_equals($challenge, self::base64url(hash('sha256', $verifier, true)));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
