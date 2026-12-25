<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * RFC 9728 metadata of the protected resource at the path after the prefix
 * (`/.well-known/oauth-protected-resource/mcp` describes `/mcp`). 404 unless OAUTH_SERVER has the site
 * and a #[RequiresScope] route lives at that path.
 */
#[AsPublicPayload(
    path: '/.well-known/oauth-protected-resource/{resource}',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
    requirements: ['resource' => self::PATH],
)]
// An OAuth client does not negotiate; a 406 would read as "no OAuth here".
#[ServedRegardlessOfAccept]
final class OAuthProtectedResourcePayload
{
    /**
     * One or more RFC 3986 path segments (pchar: unreserved, pct-encoded, sub-delims, ':' and
     * '@'): whatever concrete path a challenge names must route here (review, api#51), e.g.
     * `/items/a:b` or a percent-encoded id. Only a route-table lookup follows; nothing reads
     * the filesystem.
     */
    public const PATH = "[A-Za-z0-9._~!$&'()*+,;=:@%-]+(?:/[A-Za-z0-9._~!$&'()*+,;=:@%-]+)*";

    protected string $resource = '';

    public function getResource(): string
    {
        return $this->resource;
    }

    public function setResource(string $resource): void
    {
        $this->resource = $resource;
    }
}
