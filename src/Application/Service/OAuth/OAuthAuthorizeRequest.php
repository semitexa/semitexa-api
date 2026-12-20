<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

use Semitexa\Api\Domain\Model\OAuthClient;

/**
 * An authorization request (OAuth 2.1 §4.1.1) that passed every check: what consent shows and
 * what the code it ends in is bound to.
 */
final readonly class OAuthAuthorizeRequest
{
    public function __construct(
        public OAuthClient $client,
        public string $tenantId,
        /** Exactly as the client sent it: a loopback one may carry a port its registration did not. */
        public string $redirectUri,
        public string $codeChallenge,
        public string $resource,
        public string $scope,
        public ?string $state,
    ) {}

    /** The host consent names in full: the place the member's code is sent. */
    public function redirectHost(): string
    {
        $parts = parse_url($this->redirectUri);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';

        return $host . (is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
