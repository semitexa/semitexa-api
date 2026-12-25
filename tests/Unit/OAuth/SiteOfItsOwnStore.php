<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\OAuth;

use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/** The store of a project that binds its own: the site it names is told nowhere else. */
final class SiteOfItsOwnStore implements TenantContextStoreInterface
{
    private ?TenantContextInterface $site;

    public function __construct(string $tenantId)
    {
        $this->site = new DefaultTenantContext();
        $this->site->setLayers(new OrganizationValue($tenantId));
    }

    public function get(): TenantContextInterface
    {
        return $this->site ?? DefaultTenantContext::getInstance();
    }

    public function tryGet(): ?TenantContextInterface
    {
        return $this->site;
    }

    public function set(TenantContextInterface $context): void
    {
        $this->site = $context;
    }

    public function clear(): void
    {
        $this->site = null;
    }
}
