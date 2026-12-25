<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthTokenPayload;
use Semitexa\Api\Application\Service\OAuth\IssuedOAuthTokens;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Api\Application\Service\OAuth\OAuthTokenRefused;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Exception\RateLimitException;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/** Exchanges an authorization code, or a refresh token, for an access and a refresh token. */
#[AsPayloadHandler(payload: OAuthTokenPayload::class, resource: ResourceResponse::class)]
final class OAuthTokenHandler implements TypedHandlerInterface
{
    /** Per client address and minute: a hosted connector serves many members from a few addresses. */
    private const PER_MINUTE = 120;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OAuthClientRepositoryInterface $clients;

    #[InjectAsReadonly]
    protected OAuthTokens $tokens;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsMutable]
    protected RateLimiter $limiter;

    public function handle(OAuthTokenPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);
        $issuer = OAuthIssuer::for($this->request, $tenant);
        if ($issuer === null) {
            return OAuthMetadataResponse::notFound($resource);
        }
        $decision = $this->limiter->attempt(OAuthTokenPayload::class, self::PER_MINUTE, 60);
        if (!$decision->allowed) {
            throw new RateLimitException($decision->retryAfter, $decision->limit);
        }
        try {
            $issued = $this->exchange($tenant, $issuer, new \DateTimeImmutable());
        } catch (OAuthTokenRefused $e) {
            return OAuthMetadataResponse::json($resource, ['error' => $e->error, 'error_description' => $e->getMessage()])
                ->setStatusCode($e->error === 'invalid_client' ? 401 : 400);
        }

        return OAuthMetadataResponse::json($resource, [
            'access_token' => $issued->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => OAuthTokens::ACCESS_SECONDS,
            'refresh_token' => $issued->refreshToken,
            'scope' => $issued->scope,
        ]);
    }

    /** @throws OAuthTokenRefused */
    private function exchange(string $tenant, string $issuer, \DateTimeImmutable $now): IssuedOAuthTokens
    {
        $grantType = $this->required('grant_type');
        if (!in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            throw new OAuthTokenRefused('unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.');
        }
        $client = $this->clients->findForTenant($this->required('client_id'), $tenant)
            ?? throw new OAuthTokenRefused('invalid_client', 'This application is not registered on this site.');

        if ($grantType === 'refresh_token') {
            return $this->tokens->refresh($this->required('refresh_token'), $client->getId(), $tenant, $issuer, $this->sent('resource'), $now);
        }
        $resource = $this->required('resource');
        if (!str_starts_with($resource, $issuer . '/')) {
            // Before the code is spent: what it would give opens nothing at this address.
            throw new OAuthTokenRefused('invalid_target', 'resource must be at ' . $issuer . '.');
        }

        return $this->tokens->fromCode($this->required('code'), $client, $this->required('redirect_uri'), $resource, $this->required('code_verifier'), $now);
    }

    /** @throws OAuthTokenRefused */
    private function required(string $name): string
    {
        return $this->sent($name) ?? throw new OAuthTokenRefused('invalid_request', $name . ' is required.');
    }

    /** Read from the form only: a secret in a URL ends in logs (RFC 6749 §2.3.1). */
    private function sent(string $name): ?string
    {
        $value = $this->request->post[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
