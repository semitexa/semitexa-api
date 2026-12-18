<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Payload\Request;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Attribute\ServedRegardlessOfAccept;
use Semitexa\Core\Csrf\Attribute\CsrfExempt;
use Semitexa\Core\Http\Response\ResourceResponse;

/**
 * OAuth dynamic client registration (RFC 7591). 404 unless OAUTH_SERVER=on.
 *
 * The body is read whole by the handler, which answers in RFC 7591's error format; no
 * session takes part (a connector registers from its server), so no CSRF token either.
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
#[RateLimit(5, 60)]
#[RateLimit(20, 3600)]
final class OAuthRegisterPayload
{
}
