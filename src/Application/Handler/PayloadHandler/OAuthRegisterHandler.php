<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthRegisterPayload;
use Semitexa\Api\Application\Service\OAuth\OAuthClientMetadata;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Api\Application\Service\OAuth\OAuthRegistrationError;
use Semitexa\Api\Domain\Contract\OAuthClientRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthClient;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Orm\Application\Service\Uuid7;

/**
 * Registers a public OAuth client on this site (RFC 7591).
 *
 * A site holds at most MAX_CLIENTS; registering first removes the clients that registered a
 * day ago or more and were never used, so abandoned registrations do not fill it. Past that
 * the request is refused until some expire.
 */
#[AsPayloadHandler(payload: OAuthRegisterPayload::class, resource: ResourceResponse::class)]
final class OAuthRegisterHandler implements TypedHandlerInterface
{
    public const MAX_CLIENTS = 500;

    public const UNUSED_CLIENT_LIFETIME = '-1 day';

    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected OAuthClientRepositoryInterface $clients;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    public function handle(OAuthRegisterPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        if (OAuthIssuer::for($this->request) === null) {
            return OAuthMetadataResponse::notFound($resource);
        }
        $body = json_decode((string) $this->request->getContent(), true);
        try {
            if (!is_array($body) || ($body !== [] && array_is_list($body))) {
                throw OAuthRegistrationError::metadata('The body is a JSON object.');
            }
            $metadata = OAuthClientMetadata::from($body, $this->request->getHost());
        } catch (OAuthRegistrationError $e) {
            return OAuthMetadataResponse::json($resource, ['error' => $e->error, 'error_description' => $e->getMessage()])
                ->setStatusCode(400);
        }

        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);
        $now = new \DateTimeImmutable();
        $this->clients->purgeUnusedForTenant($tenant, $now->modify(self::UNUSED_CLIENT_LIFETIME));
        if ($this->clients->countForTenant($tenant) >= self::MAX_CLIENTS) {
            return OAuthMetadataResponse::json($resource, ['error' => 'temporarily_unavailable', 'error_description' => 'This site holds as many clients as it may; try again later.'])
                ->setStatusCode(503)
                ->setHeader('Retry-After', '3600');
        }

        $client = new OAuthClient(Uuid7::generate(), $tenant, $metadata->clientName, $metadata->redirectUris, $now);
        $this->clients->save($client);

        return OAuthMetadataResponse::json($resource, array_filter([
            'client_id' => $client->getId(),
            'client_id_issued_at' => $now->getTimestamp(),
            'client_name' => $client->getClientName(),
            'redirect_uris' => $client->getRedirectUris(),
            'grant_types' => $metadata->grantTypes,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], static fn (mixed $value): bool => $value !== null))->setStatusCode(201);
    }
}
