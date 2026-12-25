<?php

declare(strict_types=1);

namespace Semitexa\Api\Pipeline;

use Semitexa\Api\Application\Service\OAuth\OAuthChallenge;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Contract\RouteResponseDecoratorInterface;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\Request;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

#[SatisfiesServiceContract(of: RouteResponseDecoratorInterface::class)]
final class ExternalApiResponseDecorator implements RouteResponseDecoratorInterface
{
    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    public function decorate(HttpResponse $response, Request $request, ResolvedRouteMetadata $metadata): HttpResponse
    {
        // The one decorator binding there is: a protected resource's 401 names its OAuth
        // metadata here, on every route, external API or not (OAuthChallenge).
        $response = OAuthChallenge::onto($response, $request, $metadata, TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null));
        if (!$metadata->hasExtension('external_api')) {
            return $response;
        }

        $apiVersion = $metadata->extensions['api_version'] ?? null;
        if (!is_array($apiVersion)) {
            return $response;
        }

        $version = (string) ($apiVersion['version'] ?? '');
        $headers = [];
        if ($version !== '') {
            $headers['X-Api-Version'] = $version;
        }

        if (($apiVersion['deprecated_since'] ?? null) !== null) {
            $headers['Deprecation'] = (string) $apiVersion['deprecated_since'];
        }

        if (($apiVersion['sunset_date'] ?? null) !== null) {
            $headers['Sunset'] = (string) $apiVersion['sunset_date'];
        }

        return $response->withHeaders($headers);
    }
}
