<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Csrf\Attribute\CsrfExempt;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * OAuth dynamic client registration (RFC 7591). 404 unless OAUTH_SERVER has the site.
 *
 * The body is read whole by the handler, which answers in RFC 7591's error format; no
 * session takes part (a connector registers from its server), so no CSRF token either.
 * Its rate limits are the handler's, counted only once the server is on for this host: a
 * #[RateLimit] runs first and would answer 429 where the route is not there (review, api#52).
 */
#[AsPublicPayload(
    path: '/oauth/register',
    methods: ['POST'],
    responseWith: ResourceResponse::class,
    consumes: ['application/json'],
    produces: ['application/json'],
)]
#[ServedRegardlessOfAccept]
#[CsrfExempt]
final class OAuthRegisterPayload
{
}
