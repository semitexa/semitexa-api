<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/**
 * An authorization request refused (OAuth 2.1 §4.1.2.1).
 *
 * Without a known client and one of its redirect URIs the member is told on the page and nothing
 * is sent anywhere: redirecting would make this site an open redirector. Past those, the error
 * goes back to the client's redirect URI with the state it sent.
 */
final class OAuthAuthorizeError extends \RuntimeException
{
    private function __construct(
        public readonly string $error,
        string $description,
        public readonly ?OAuthAuthorizeRequest $redirectTo,
    ) {
        parent::__construct($description);
    }

    /** Shown on the page: there is no redirect URI this site may send it to. */
    public static function onPage(string $description): self
    {
        return new self('invalid_request', $description, null);
    }

    /** Sent to the client's checked redirect URI, as error, error_description and state. */
    public static function toClient(string $error, string $description, OAuthAuthorizeRequest $request): self
    {
        return new self($error, $description, $request);
    }

    /**
     * The redirect URI with the error, error_description, state and iss parameters
     * (RFC 9207: iss tells the client which server answered); null when it is shown on the page.
     */
    public function redirectUrl(string $issuer): ?string
    {
        if ($this->redirectTo === null) {
            return null;
        }
        $query = ['error' => $this->error, 'error_description' => $this->getMessage()];
        if ($this->redirectTo->state !== null) {
            $query['state'] = $this->redirectTo->state;
        }
        $query['iss'] = $issuer;
        $uri = $this->redirectTo->redirectUri;

        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
