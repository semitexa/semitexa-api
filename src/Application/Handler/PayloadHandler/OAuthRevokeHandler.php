<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthRevokePayload;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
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

/**
 * Ends the connection a token belongs to. 200 whether or not there was one (RFC 7009 §2.2), so the
 * answer never tells a guessed token, or another application's, from one that is not there.
 */
#[AsPayloadHandler(payload: OAuthRevokePayload::class, resource: ResourceResponse::class)]
final class OAuthRevokeHandler implements TypedHandlerInterface
{
    /** Per client address and minute, as the token endpoint's. */
    private const PER_MINUTE = 120;

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OAuthTokens $tokens;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsMutable]
    protected RateLimiter $limiter;

    public function handle(OAuthRevokePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);
        if (OAuthIssuer::for($this->request, $tenant) === null) {
            return OAuthMetadataResponse::notFound($resource);
        }
        $decision = $this->limiter->attempt(OAuthRevokePayload::class, self::PER_MINUTE, 60);
        if (!$decision->allowed) {
            throw new RateLimitException($decision->retryAfter, $decision->limit);
        }
        // From the form only, as at the token endpoint. token_type_hint is a hint: the token says what it is.
        $token = $this->request->post['token'] ?? null;
        $clientId = $this->request->post['client_id'] ?? null;
        if (!is_string($token) || $token === '' || !is_string($clientId) || $clientId === '') {
            return OAuthMetadataResponse::json($resource, ['error' => 'invalid_request', 'error_description' => 'token and client_id are required.'])
                ->setStatusCode(400);
        }
        $this->tokens->revokeByToken($token, $clientId, $tenant, new \DateTimeImmutable());

        return OAuthMetadataResponse::json($resource, []);
    }
}
