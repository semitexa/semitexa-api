<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Application\Payload\Request\OAuthProtectedResourcePayload;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\Http\RoutePathPattern;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Request;

/**
 * A 401 from a protected resource tells an OAuth client where to start (RFC 6750 §3,
 * RFC 9728 §5.1): `WWW-Authenticate: Bearer resource_metadata="…", scope="…"`. The MCP
 * authorization spec makes this header the client's first step; without it claude.ai and
 * ChatGPT connectors cannot discover the server at all.
 */
final class OAuthChallenge
{
    /** @param string $tenantId the site the request belongs to */
    public static function onto(HttpResponse $response, Request $request, ResolvedRouteMetadata $metadata, string $tenantId): HttpResponse
    {
        if ($response->statusCode !== 401) {
            return $response;
        }
        $issuer = OAuthIssuer::for($request, $tenantId);
        if ($issuer === null) {
            return $response;
        }
        $scopes = OAuthIssuer::scopesAt($metadata->path, static fn (): string => $metadata->requestClass);
        if ($scopes === null) {
            return $response;
        }

        // The path the client asked for, not the route's template (review, api#51): a
        // client follows this URL, and `/items/{id}` routes nowhere; `/items/42` does.
        // Only a path the document route takes back as it is (review, api#51): a trailing
        // slash, an empty or a dot segment would name a URL that answers 404, or another
        // resource. Such a request gets the plain 401; the client calls the canonical URL.
        $path = $request->getPath();
        if ($path !== '/' && !self::representable($path)) {
            return $response;
        }
        // Only a path the route itself answers to (tk-oauth-challenge-locale-stripped-path): a
        // route reached through a rewritten path, /uk/mcp routed as /mcp after the locale prefix
        // was taken off, would name a document that looks /uk/mcp up and answers 404. Such a
        // request gets the plain 401 too; the client calls the canonical URL.
        if (preg_match(RoutePathPattern::compile($metadata->path, $metadata->requirements)['regex'], $path) !== 1) {
            return $response;
        }

        $challenge = sprintf(
            'Bearer resource_metadata="%s", scope="%s"',
            OAuthIssuer::protectedResourceMetadataUrl($issuer, $path),
            implode(' ', $scopes),
        );

        // Beside a challenge the route already sent, never over it (review, api#51): a client
        // that authenticates the other way keeps its guidance.
        // Under the name the route used, whatever its case: two keys would reach the emitter.
        $name = 'WWW-Authenticate';
        foreach (array_keys($response->getHeaders()) as $existing) {
            if (strcasecmp((string) $existing, $name) === 0) {
                return $response->withHeaders([(string) $existing => [$challenge]]);
            }
        }

        return $response->withHeaders([$name => $challenge]);
    }

    private static function representable(string $path): bool
    {
        if (preg_match('#^/' . OAuthProtectedResourcePayload::PATH . '$#', $path) !== 1) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            // Decoded first: `.%2e` and `%2e.` are `..` to a client's URL parser too.
            if (in_array(rawurldecode($segment), ['.', '..'], true)) {
                return false;
            }
        }

        return true;
    }
}
