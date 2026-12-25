<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Http\Response\ResourceResponse;

/** RFC 8414 metadata of this site's authorization server. 404 unless OAUTH_SERVER has the site. */
#[AsPublicPayload(
    path: '/.well-known/oauth-authorization-server',
    methods: ['GET'],
    responseWith: ResourceResponse::class,
    produces: ['application/json'],
)]
#[ServedRegardlessOfAccept]
final class OAuthAuthorizationServerPayload
{
}
