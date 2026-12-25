<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Attribute\RequiresScope;
use Semitexa\Core\Environment;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;

/**
 * Who this site is to an OAuth client: the issuer and the resources it protects.
 *
 * Off unless the project sets OAUTH_SERVER: `on` for every site of the app, or the sites that
 * have it, by tenant id (`cloud,museum`; the root site is `default`). The issuer is an address
 * the project states and nothing a request says: a client that trusts the metadata trusts its
 * URLs, so a Host or X-Forwarded-Host header must never choose them. A request that reached
 * another host gets no issuer at all, so one site's metadata is never served under another's
 * name.
 *
 * APP_URL, which an app has once, is the root site's address. Any other site, and the root one where
 * APP_URL gives none, is at its TENANT_<ID>_PUBLIC_DOMAIN; a site without one is at APP_URL only when
 * that host is among its own TENANT_<ID>_DOMAINS: a site reached at another's address by a header or
 * a path has no issuer.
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

    /**
     * The issuer for this request; null when the server is off here, the site states no address,
     * or the request came to another host.
     *
     * @param string|null $tenantId the site, as the injected TenantContextStoreInterface names it: a
     *                              project may bind its own. Without it, the framework's store is asked
     */
    public static function for(Request $request, ?string $tenantId = null): ?string
    {
        $tenantId ??= TenantContextAccess::tenantIdOrDefault((new DefaultTenantContextStore())->tryGet());
        if (!self::isServedOn($tenantId)) {
            return null;
        }
        $host = $request->getHost();

        return array_find(self::addressesOf($tenantId), static fn (string $issuer): bool => $host === parse_url($issuer, PHP_URL_HOST));
    }

    public static function isServedOn(string $tenantId): bool
    {
        $setting = strtolower(trim((string) Environment::getEnvValue(self::ENABLE, 'off')));

        return $setting === 'on' || (!in_array($setting, ['', '0', 'off', 'false', 'no'], true)
            && in_array(strtolower($tenantId), array_map(trim(...), explode(',', $setting)), true));
    }

    /**
     * Where the site is, as the project states it: its public address, and where a developer has it.
     *
     * @return list<string>
     */
    private static function addressesOf(string $tenantId): array
    {
        $public = self::domainsOf($tenantId, 'PUBLIC_DOMAIN', 'PUBLIC_DOMAINS')[0] ?? null;
        $own = self::domainsOf($tenantId, 'DOMAIN', 'DOMAINS');
        $address = self::origin((string) Environment::getEnvValue('APP_URL', ''));
        if ($public !== null && ($tenantId !== 'default' || $address === null)) {
            $address = self::origin((self::staysOnTheMachine((string) self::hostOf($public)) ? 'http://' : 'https://') . $public);
        } elseif ($tenantId !== 'default' && !in_array(parse_url((string) $address, PHP_URL_HOST), array_map(self::hostOf(...), $own), true)) {
            $address = null; // the app's address, and not one of this site's
        }

        return array_values(array_filter([$address, ...array_map(static fn (string $domain): ?string => self::origin('http://' . $domain), $own)]));
    }

    /** @return list<string> what the project states for the site under these names, in their order */
    private static function domainsOf(string $tenantId, string ...$settings): array
    {
        $named = 'TENANT_' . strtoupper((string) preg_replace('/[^A-Z0-9_]+/i', '_', $tenantId)) . '_';
        $stated = array_map(static fn (string $setting): string => (string) Environment::getEnvValue($named . $setting, ''), $settings);

        return array_values(array_filter(array_map(trim(...), explode(',', strtolower(implode(',', $stated))))));
    }

    private static function hostOf(string $domain): ?string
    {
        $host = parse_url('http://' . $domain, PHP_URL_HOST);

        return is_string($host) ? $host : null;
    }

    /**
     * An address as an issuer: an https origin with no path, query, fragment or credentials;
     * plain http only for a host that never leaves the machine (localhost, a loopback
     * address, *.test, *.localhost), where a developer tries the flow.
     */
    private static function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));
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
