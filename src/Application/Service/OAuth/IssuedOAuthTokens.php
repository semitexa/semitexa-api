<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Service\OAuth;

/** The tokens of one answer of the token endpoint, shown this once. */
final readonly class IssuedOAuthTokens
{
    public function __construct(
        #[\SensitiveParameter] public string $accessToken,
        #[\SensitiveParameter] public string $refreshToken,
        public string $scope,
    ) {}
}
