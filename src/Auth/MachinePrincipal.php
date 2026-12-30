<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Auth\ActsForAccountInterface;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppAccessSubjectSourceInterface;

/**
 * AuthenticatableInterface adapter that wraps a MachineCredential.
 *
 * The pipeline and authorization layer receive this as $context->authResult->user
 * for routes authenticated via machine credentials. Handlers and pipeline listeners
 * can cast to MachinePrincipal to access scope information.
 *
 * Example in a pipeline listener:
 * ```php
 * $user = $context->authResult?->user;
 * if ($user instanceof MachinePrincipal) {
 *     $user->credential->hasScope('orders:write') || throw new AccessDeniedException();
 * }
 * ```
 */
final readonly class MachinePrincipal implements AuthenticatableInterface, ActsForAccountInterface, AppAccessSubjectSourceInterface
{
    public function __construct(
        public readonly MachineCredential $credential,
    ) {}

    public function getId(): string
    {
        return $this->credential->getId();
    }

    public function getAuthIdentifierName(): string
    {
        return 'machine_credential_id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->credential->getId();
    }

    public function getClientName(): string
    {
        return $this->credential->getClientName();
    }

    /** @return list<string> */
    public function getScopes(): array
    {
        return $this->credential->getScopes();
    }

    public function hasScope(string $scope): bool
    {
        return $this->credential->hasScope($scope);
    }

    /** The account a personal access token acts as; null for a service credential. */
    public function actingAccountId(): ?string
    {
        return $this->credential->getOwnerUserId();
    }

    /**
     * Who the credential is to the rule that says which apps a site has open, as `POST /mcp` has it
     * (semitexa/mcp): a personal access token is its account and no more; a service credential bound to
     * no site is the operator, the install's owner; one bound to a site is that site, there and nowhere else.
     */
    public function appAccessSubject(?string $tenantId): AppAccessSubject
    {
        $account = $this->credential->getOwnerUserId();
        if ($account !== null) {
            return $account !== '' ? AppAccessSubject::account($account) : AppAccessSubject::guest();
        }
        $boundTo = $this->credential->getTenantId();
        if ($boundTo === null) {
            return AppAccessSubject::owner($this->credential->getId());
        }

        // The root site is `default` to a credential and '' to the rule; a credential bound to '' is a
        // broken one, which authenticates nowhere.
        return $boundTo !== '' && $tenantId === ($boundTo === 'default' ? '' : $boundTo) ? AppAccessSubject::siteCredential($tenantId) : AppAccessSubject::guest();
    }
}
