<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/** A token request refused, in RFC 6749 §5.2 terms. */
final class OAuthTokenRefused extends \RuntimeException
{
    public function __construct(public readonly string $error, string $description)
    {
        parent::__construct($description);
    }
}
