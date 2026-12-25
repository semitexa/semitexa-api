<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Csrf\Attribute\CsrfExempt;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * The OAuth revocation endpoint (RFC 7009): an application disconnects itself. 404 unless OAUTH_SERVER has the site.
 *
 * The handler reads the form. No session takes part, so no CSRF token: what admits a request is the
 * token it gives back.
 */
#[AsPublicPayload(
    path: '/oauth/revoke',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/x-www-form-urlencoded'],
    produces: ['application/json'],
)]
#[ServedRegardlessOfAccept]
#[CsrfExempt]
final class OAuthRevokePayload
{
}
