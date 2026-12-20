<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;

/**
 * An authorization code the token endpoint does not take (RFC 6749 §5.2 invalid_grant).
 *
 * $replayed is set when the code had already been redeemed: someone holds a copy of it, so
 * whatever the first redemption granted is to be revoked (OAuth 2.1 §4.1.3).
 */
final class OAuthCodeRefused extends \RuntimeException
{
    public readonly string $error;

    public function __construct(string $description, public readonly ?OAuthAuthorizationCode $replayed = null)
    {
        $this->error = 'invalid_grant';
        parent::__construct($description);
    }
}
