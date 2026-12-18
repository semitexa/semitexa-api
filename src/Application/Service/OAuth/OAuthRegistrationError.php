<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/** A registration request refused, with its RFC 7591 §3.2.2 error code. */
final class OAuthRegistrationError extends \RuntimeException
{
    public function __construct(public readonly string $error, string $description)
    {
        parent::__construct($description);
    }

    public static function redirect(string $description): self
    {
        return new self('invalid_redirect_uri', $description);
    }

    public static function metadata(string $description): self
    {
        return new self('invalid_client_metadata', $description);
    }
}
