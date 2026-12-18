<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * How a metadata document leaves: JSON any origin may read (a browser-based client fetches
 * it cross-site, RFC 8414 §3 / MCP authorization spec), never cached. A 404 says nothing
 * about why: off, unconfigured and another host look the same from outside.
 */
final class OAuthMetadataResponse
{
    /** @param array<string, mixed> $document */
    public static function json(ResourceResponse $resource, array $document): ResourceResponse
    {
        return $resource
            ->setContent(json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Access-Control-Allow-Origin', '*')
            // no-store: the document depends on the tenant the router resolved, which no cache
            // keyed on the URL can tell apart, shared or the client's own (review, api#51). A
            // client reads it once per connection setup; there is nothing worth caching.
            ->setHeader('Cache-Control', 'no-store');
    }

    public static function notFound(ResourceResponse $resource): ResourceResponse
    {
        return $resource
            ->setStatusCode(404)
            ->setContent('{"error":"not_found"}')
            ->setHeader('Content-Type', 'application/json')
            ->setHeader('Cache-Control', 'no-store');
    }
}
