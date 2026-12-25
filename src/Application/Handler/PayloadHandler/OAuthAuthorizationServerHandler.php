<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthAuthorizationServerPayload;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

#[AsPayloadHandler(payload: OAuthAuthorizationServerPayload::class, resource: ResourceResponse::class)]
final class OAuthAuthorizationServerHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    public function handle(OAuthAuthorizationServerPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $issuer = OAuthIssuer::for($this->request, TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null));
        if ($issuer === null) {
            return OAuthMetadataResponse::notFound($resource);
        }

        return OAuthMetadataResponse::json($resource, OAuthIssuer::authorizationServerMetadata($issuer));
    }
}
