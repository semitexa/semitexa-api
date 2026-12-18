<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * RFC 9728 metadata of the protected resource at the path after the prefix
 * (`/.well-known/oauth-protected-resource/mcp` describes `/mcp`). 404 unless OAUTH_SERVER=on
 * and a #[RequiresScope] route lives at that path.
 */
#[AsPublicPayload(
    path: '/.well-known/oauth-protected-resource/{resource}',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
    requirements: ['resource' => '[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*'],
)]
// An OAuth client does not negotiate; a 406 would read as "no OAuth here".
#[ServedRegardlessOfAccept]
final class OAuthProtectedResourcePayload
{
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
