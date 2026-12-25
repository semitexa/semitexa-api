<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Csrf\Attribute\CsrfExempt;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * The OAuth token endpoint (RFC 6749 §3.2). 404 unless OAUTH_SERVER has the site.
 *
 * The handler reads the form and answers in RFC 6749's error format. No session takes part, so no
 * CSRF token: what admits a request is the code with its PKCE verifier, or the refresh token.
 */
#[AsPublicPayload(
    path: '/oauth/token',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/x-www-form-urlencoded'],
    produces: ['application/json'],
)]
#[ServedRegardlessOfAccept]
#[CsrfExempt]
final class OAuthTokenPayload
{
}
