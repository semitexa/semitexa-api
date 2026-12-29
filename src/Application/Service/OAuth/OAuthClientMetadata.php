<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/**
 * A dynamic client registration request (RFC 7591), checked: what a public client may
 * register on this site, and nothing it may not.
 *
 * Redirect URIs are https, or http on a loopback address for a native client (RFC 8252
 * §7.3); never another scheme (javascript:, data:, a custom one), a fragment, credentials or
 * a wildcard. The client name is the client's own word: control characters go, it is cut to
 * a length a consent page can show, and a name that could pass for an address or for this
 * site is set aside, so consent names the client by its redirect host alone.
 */
final readonly class OAuthClientMetadata
{
    public const MAX_REDIRECT_URIS = 5;

    public const MAX_URI_LENGTH = 2000;

    public const MAX_NAME_LENGTH = 64;

    public const LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    private const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    /**
     * What every client is registered with, whatever it asked for within GRANT_TYPES: the
     * choice is the server's to make (RFC 7591 §3.2.1), so no later step has to remember a
     * per-client one (review, api#52).
     */
    public const REGISTERED_GRANT_TYPES = self::GRANT_TYPES;

    /**
     * @param non-empty-list<string> $redirectUris
     */
    private function __construct(
        public array $redirectUris,
        public ?string $clientName,
    ) {}

    /**
     * @param array<mixed> $request the decoded JSON body
     * @param string $siteHost this site's host, which a client name must not pass for
     * @throws OAuthRegistrationError
     */
    public static function from(array $request, string $siteHost): self
    {
        $method = $request['token_endpoint_auth_method'] ?? 'none';
        if ($method !== 'none') {
            throw OAuthRegistrationError::metadata('Only public clients register here: token_endpoint_auth_method must be "none".');
        }
        $responseTypes = $request['response_types'] ?? ['code'];
        if ($responseTypes !== ['code']) {
            throw OAuthRegistrationError::metadata('response_types must be ["code"].');
        }
        $grantTypes = $request['grant_types'] ?? ['authorization_code'];
        if (!is_array($grantTypes) || !array_is_list($grantTypes) || !in_array('authorization_code', $grantTypes, true)
            || array_filter($grantTypes, static fn (mixed $grant): bool => !in_array($grant, self::GRANT_TYPES, true)) !== []) {
            throw OAuthRegistrationError::metadata('grant_types must hold "authorization_code" and may add "refresh_token", nothing else.');
        }
        return new self(self::redirectUris($request['redirect_uris'] ?? null), self::clientName($request['client_name'] ?? null, $siteHost));
    }

    /** @return non-empty-list<string> */
    private static function redirectUris(mixed $uris): array
    {
        if (!is_array($uris) || !array_is_list($uris) || $uris === []) {
            throw OAuthRegistrationError::redirect('redirect_uris must be a non-empty list.');
        }
        if (count($uris) > self::MAX_REDIRECT_URIS) {
            throw OAuthRegistrationError::redirect('At most ' . self::MAX_REDIRECT_URIS . ' redirect URIs.');
        }
        $checked = [];
        foreach ($uris as $uri) {
            if (!is_string($uri)) {
                throw OAuthRegistrationError::redirect('Each redirect URI is a string.');
            }
            self::checkRedirectUri($uri);
            $checked[$uri] = $uri;
        }

        return array_values($checked);
    }

    private static function checkRedirectUri(string $uri): void
    {
        if ($uri === '' || strlen($uri) > self::MAX_URI_LENGTH || preg_match('/[\x00-\x20\x7f]/', $uri) === 1) {
            throw OAuthRegistrationError::redirect('A redirect URI is 1 to ' . self::MAX_URI_LENGTH . ' characters with no space or control character.');
        }
        if (str_contains($uri, '#') || str_contains($uri, '*')) {
            throw OAuthRegistrationError::redirect('A redirect URI has no fragment and no wildcard: ' . $uri);
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw OAuthRegistrationError::redirect('A redirect URI is an absolute URL with a host and no credentials: ' . $uri);
        }
        if (!self::hasPlainPort($uri)) {
            throw OAuthRegistrationError::redirect('The port of a redirect URI is a number from 1 to 65535: ' . $uri);
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!self::isHost($host)) {
            throw OAuthRegistrationError::redirect('A redirect URI names a valid host: ' . $uri);
        }
        if ($scheme === 'https' || ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, true))) {
            return;
        }

        throw OAuthRegistrationError::redirect('A redirect URI is https, or http on a loopback address: ' . $uri);
    }

    /** Whether what stands after the host is a port, or there is none: parse_url() reads `1;x`, `+1` and `01` as 1. It refuses one past 65535. */
    public static function hasPlainPort(string $uri): bool
    {
        return preg_match('~^[a-z][a-z0-9+.-]*://(?:\[[^]/?#]*]|[^][:/?#]*)(?::(?:[1-9][0-9]{0,4})?)?(?=[/?#]|$)~iD', $uri) === 1;
    }

    /**
     * A DNS name (ASCII, punycode for an IDN) or a bracketed IPv6 literal; parse_url() takes
     * any bracketed text as a host (review, api#52).
     */
    private static function isHost(string $host): bool
    {
        if (str_starts_with($host, '[')) {
            return str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return strlen($host) <= 253
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1;
    }

    private static function clientName(mixed $name, string $siteHost): ?string
    {
        if ($name === null) {
            return null;
        }
        if (!is_string($name)) {
            throw OAuthRegistrationError::metadata('client_name is a string.');
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{C}+/u', '', $name)));
        if ($clean === '' || preg_match('//u', $name) !== 1) {
            return null;
        }
        $clean = mb_substr($clean, 0, self::MAX_NAME_LENGTH);

        return self::couldPassForAnAddressOr($clean, $siteHost) ? null : $clean;
    }

    /** A URL, an e-mail-like or dotted name, or one that holds this site's host or its first label. */
    private static function couldPassForAnAddressOr(string $name, string $siteHost): bool
    {
        $folded = mb_strtolower(class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($name, \Normalizer::FORM_KC) : $name);
        if (str_contains($folded, '://') || str_contains($folded, '@') || preg_match('/[\p{L}\p{N}-]\.[\p{L}]{2,}/u', $folded) === 1) {
            return true;
        }
        $host = strtolower($siteHost);
        $label = explode('.', $host)[0];

        return ($host !== '' && str_contains($folded, $host)) || (strlen($label) >= 4 && str_contains($folded, $label));
    }
}
