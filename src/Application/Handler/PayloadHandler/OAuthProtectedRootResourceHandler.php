<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthProtectedRootResourcePayload;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

#[AsPayloadHandler(payload: OAuthProtectedRootResourcePayload::class, resource: ResourceResponse::class)]
final class OAuthProtectedRootResourceHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected RouteRegistry $routes;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    public function handle(OAuthProtectedRootResourcePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);

        return OAuthProtectedResourceHandler::document($this->request, $tenant, $this->routes, '/', $resource);
    }
}
