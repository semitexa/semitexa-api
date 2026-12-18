<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Core\Environment;
use Semitexa\Core\Request;

/**
 * Who this site is to an OAuth client: the issuer and the resources it protects.
 *
 * Off unless the project sets OAUTH_SERVER=on. The issuer is APP_URL's origin and nothing a
 * request says: a client that trusts the metadata trusts its URLs, so a Host or
 * X-Forwarded-Host header must never choose them. A request that reached another host gets
 * no issuer at all, so one site's metadata is never served under another's name.
 *
 * A protected resource is a route carrying #[RequiresScope]: those are the only routes an
 * account's token reaches (RequiresScopeListener), so they are the only ones an OAuth client
 * can be sent to.
 */
final class OAuthIssuer
{
    public const ENABLE = 'OAUTH_SERVER';

    public const PROTECTED_RESOURCE_PATH = '/.well-known/oauth-protected-resource';

    public const AUTHORIZATION_SERVER_PATH = '/.well-known/oauth-authorization-server';

    private const METHODS = ['POST', 'GET', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    public static function enabled(): bool
    {
        return strtolower(trim((string) Environment::getEnvValue(self::ENABLE, ''))) === 'on';
    }

    /** The issuer for this request; null when the server is off, unconfigured, or the request came to another host. */
    public static function for(Request $request): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $issuer = self::configured();
        if ($issuer === null) {
            return null;
        }
        $host = $request->getHost();

        return $host !== '' && $host === parse_url($issuer, PHP_URL_HOST) ? $issuer : null;
    }

    /**
     * APP_URL as an issuer: an https origin with no path, query, fragment or credentials;
     * plain http only for a host that never leaves the machine (localhost, a loopback
     * address, *.test, *.localhost), where a developer tries the flow.
     */
    public static function configured(): ?string
    {
        $parts = parse_url(trim((string) Environment::getEnvValue('APP_URL', '')));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme !== 'https' && !($scheme === 'http' && self::staysOnTheMachine($host))) {
            return null;
        }

        return $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * The scopes a route at $path requires, or null when no route there is a protected resource.
     *
     * @param callable(string $path, string $method): ?string $requestClassAt the payload class a path routes to
     * @return non-empty-list<string>|null
     */
    public static function scopesAt(string $path, callable $requestClassAt): ?array
    {
        // Every method a challenge can come from (review, api#51): a PUT- or HEAD-only resource
        // whose 401 names this document must find it, and the document lists the scopes of
        // every operation at the path, not of the first one found.
        $scopes = [];
        foreach (self::METHODS as $method) {
            $class = $requestClassAt($path, $method);
            if ($class === null || !class_exists($class)) {
                continue;
            }
            for ($ref = new \ReflectionClass($class); $ref !== false; $ref = $ref->getParentClass()) {
                $attributes = $ref->getAttributes(RequiresScope::class);
                if ($attributes !== []) {
                    $scopes = [...$scopes, ...$attributes[0]->newInstance()->scopes];
                    break;
                }
            }
        }

        return $scopes === [] ? null : array_values(array_unique($scopes));
    }

    /**
     * The RFC 9728 document for the resource at $path.
     *
     * @param non-empty-list<string> $scopes
     * @return array<string, mixed>
     */
    public static function protectedResourceMetadata(string $issuer, string $path, array $scopes): array
    {
        return [
            'resource' => $issuer . $path,
            'authorization_servers' => [$issuer],
            'scopes_supported' => $scopes,
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * The RFC 8414 document. Public clients only, PKCE S256 only: a connector holds no secret
     * worth the name, and `plain` would hand the code to whoever reads the redirect.
     *
     * @return array<string, mixed>
     */
    public static function authorizationServerMetadata(string $issuer): array
    {
        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'registration_endpoint' => $issuer . '/oauth/register',
            'revocation_endpoint' => $issuer . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    /** Where an OAuth client reads the metadata of the resource at $path (RFC 9728 §3.1: inserted after the well-known prefix). */
    public static function protectedResourceMetadataUrl(string $issuer, string $path): string
    {
        return $issuer . self::PROTECTED_RESOURCE_PATH . ($path === '/' ? '' : $path);
    }

    private static function staysOnTheMachine(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.localhost');
    }
}
