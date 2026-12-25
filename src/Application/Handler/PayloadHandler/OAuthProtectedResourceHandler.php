<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Handler\PayloadHandler;

use Semitexa\Api\Application\Payload\Request\OAuthProtectedResourcePayload;
use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthMetadataResponse;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

#[AsPayloadHandler(payload: OAuthProtectedResourcePayload::class, resource: ResourceResponse::class)]
final class OAuthProtectedResourceHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected Request $request;

    #[InjectAsReadonly]
    protected RouteRegistry $routes;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    public function handle(OAuthProtectedResourcePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        // The raw suffix of the request path, not the hydrated parameter (review, api#51): the
        // hydrator decodes it, and `/items/a%2Fb` would be looked up as `/items/a/b`.
        $path = substr($this->request->getPath(), strlen(OAuthIssuer::PROTECTED_RESOURCE_PATH));

        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);

        return self::document($this->request, $tenant, $this->routes, $path === '' ? '/' : $path, $resource);
    }

    /** The document for the resource at $path; shared with the root route's handler. */
    public static function document(Request $request, string $tenantId, RouteRegistry $routes, string $path, ResourceResponse $resource): ResourceResponse
    {
        $issuer = OAuthIssuer::for($request, $tenantId);
        $scopes = $issuer === null ? null : OAuthIssuer::scopesAt(
            $path,
            static fn (string $at, string $method): ?string => $routes->findRouteTyped($at, $method)?->requestClass,
        );
        if ($issuer === null || $scopes === null) {
            return OAuthMetadataResponse::notFound($resource);
        }

        return OAuthMetadataResponse::json($resource, OAuthIssuer::protectedResourceMetadata($issuer, $path, $scopes));
    }
}
