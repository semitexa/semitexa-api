<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Core\Discovery\ResolvedRouteMetadata;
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
    public static function onto(HttpResponse $response, Request $request, ResolvedRouteMetadata $metadata): HttpResponse
    {
        if ($response->statusCode !== 401) {
            return $response;
        }
        $issuer = OAuthIssuer::for($request);
        if ($issuer === null) {
            return $response;
        }
        $scopes = OAuthIssuer::scopesAt($metadata->path, static fn (): string => $metadata->requestClass);
        if ($scopes === null) {
            return $response;
        }

        // The path the client asked for, not the route's template (review, api#51): a
        // client follows this URL, and `/items/{id}` routes nowhere; `/items/42` does.
        $challenge = sprintf(
            'Bearer resource_metadata="%s", scope="%s"',
            OAuthIssuer::protectedResourceMetadataUrl($issuer, $request->getPath()),
            implode(' ', $scopes),
        );

        // Beside a challenge the route already sent, never over it (review, api#51): a client
        // that authenticates the other way keeps its guidance.
        return $response->withHeaders(['WWW-Authenticate' => isset($response->getHeaders()['WWW-Authenticate']) ? [$challenge] : $challenge]);
    }
}
