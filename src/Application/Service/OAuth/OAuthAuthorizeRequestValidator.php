<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;

/**
 * Checks an authorization request (OAuth 2.1 §4.1.1) before anyone is asked to consent.
 *
 * The client and its redirect URI come first: until both are known, a refusal is shown on the
 * page, never sent. The redirect URI matches a registered one exactly; for a loopback one only
 * the port may differ, as a native client picks it at run time (RFC 8252 §7.3). PKCE is S256
 * alone, and the resource is this site's own, so a code can only become a token for it.
 */
#[AsService]
final class OAuthAuthorizeRequestValidator
{
    #[InjectAsReadonly]
    protected OAuthClientRepositoryInterface $clients;

    /** The length of an S256 challenge: base64url of 32 bytes, unpadded. */
    private const CHALLENGE = '/\A[A-Za-z0-9_-]{43}\z/';

    private const MAX_STATE_LENGTH = 1000;

    /**
     * @param array<array-key, mixed> $query the request's parameters as they came
     * @param string $resource this site's protected resource, e.g. <issuer>/mcp
     *
     * @throws OAuthAuthorizeError
     */
    public function validate(array $query, string $tenantId, string $resource): OAuthAuthorizeRequest
    {
        $clientId = self::one($query, 'client_id');
        $client = $clientId === null ? null : $this->clients->findForTenant($clientId, $tenantId);
        if ($client === null) {
            throw OAuthAuthorizeError::onPage('This application is not registered on this site.');
        }
        $redirectUri = self::one($query, 'redirect_uri');
        if ($redirectUri === null || !self::registered($redirectUri, $client->getRedirectUris())) {
            throw OAuthAuthorizeError::onPage('The address this application asked to be sent back to is not one it registered.');
        }
        $state = self::one($query, 'state');
        if ($state !== null && strlen($state) > self::MAX_STATE_LENGTH) {
            // Refused, not dropped, and with the state it sent: a client that gets no state back
            // cannot tell this answer is its own (review, api#55).
            throw OAuthAuthorizeError::toClient('invalid_request', 'state is at most ' . self::MAX_STATE_LENGTH . ' characters.', new OAuthAuthorizeRequest($client, $tenantId, $redirectUri, '', $resource, MachineCredentialIssuer::ACCOUNT_SCOPE, $state));
        }
        $request = new OAuthAuthorizeRequest($client, $tenantId, $redirectUri, '', $resource, MachineCredentialIssuer::ACCOUNT_SCOPE, $state);

        if (self::one($query, 'response_type') !== 'code') {
            throw OAuthAuthorizeError::toClient('unsupported_response_type', 'response_type must be code.', $request);
        }
        if (self::one($query, 'code_challenge_method') !== 'S256') {
            throw OAuthAuthorizeError::toClient('invalid_request', 'PKCE with code_challenge_method S256 is required.', $request);
        }
        $challenge = self::one($query, 'code_challenge');
        if ($challenge === null || preg_match(self::CHALLENGE, $challenge) !== 1) {
            throw OAuthAuthorizeError::toClient('invalid_request', 'code_challenge must be an S256 challenge: 43 base64url characters.', $request);
        }
        if (self::one($query, 'resource') !== $resource) {
            throw OAuthAuthorizeError::toClient('invalid_target', 'resource must be ' . $resource . '.', $request);
        }
        // A scope given as anything but a string is malformed, not absent (review, api#55).
        if (array_key_exists('scope', $query) && !is_string($query['scope'])) {
            throw OAuthAuthorizeError::toClient('invalid_request', 'scope must be a string.', $request);
        }
        $scope = self::one($query, 'scope');
        if ($scope !== null && $scope !== MachineCredentialIssuer::ACCOUNT_SCOPE) {
            throw OAuthAuthorizeError::toClient('invalid_scope', 'The only scope is ' . MachineCredentialIssuer::ACCOUNT_SCOPE . '.', $request);
        }

        return new OAuthAuthorizeRequest($client, $tenantId, $redirectUri, $challenge, $resource, MachineCredentialIssuer::ACCOUNT_SCOPE, $state);
    }

    /**
     * A parameter given as one non-empty string; a list (`client_id[]=`) counts as missing.
     *
     * @param array<array-key, mixed> $query
     */
    private static function one(array $query, string $name): ?string
    {
        $value = $query[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param list<string> $registered */
    public static function registered(string $redirectUri, array $registered): bool
    {
        // First: one kept from before may have no port there itself (review, api#65).
        if (!OAuthClientMetadata::hasPlainPort($redirectUri)) {
            return false;
        }
        if (in_array($redirectUri, $registered, true)) {
            return true;
        }
        $asked = self::loopback($redirectUri);
        if ($asked === null) {
            return false;
        }
        foreach ($registered as $uri) {
            if (self::loopback($uri) === $asked) {
                return true;
            }
        }

        return false;
    }

    /** An http loopback URI with its port taken out, or null for any other. */
    private static function loopback(string $uri): ?string
    {
        // Checked before parse_url(), which turns a control character into "_": a CR LF the
        // registered URI did not have would otherwise match it and reach the Location header
        // (review, O4a). The length is registration's, so a padded port cannot outgrow it either.
        if (strlen($uri) > OAuthClientMetadata::MAX_URI_LENGTH || preg_match('/[\x00-\x20\x7f]/', $uri) === 1) {
            return null;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || !OAuthClientMetadata::hasPlainPort($uri)) {
            return null;
        }
        // Scheme and host in any case, as registration took them; the path as it is (review, api#55).
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'http' || !in_array($host, OAuthClientMetadata::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return 'http://' . $host . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
