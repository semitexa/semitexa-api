<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * RFC 9728 metadata of a protected resource at `/` itself: the bare well-known path, which
 * the `{resource}` route cannot reach (review, api#51). 404 unless OAUTH_SERVER has the site and a
 * #[RequiresScope] route lives at `/`.
 */
#[AsPublicPayload(
    path: '/.well-known/oauth-protected-resource',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
#[ServedRegardlessOfAccept]
final class OAuthProtectedRootResourcePayload
{
}
