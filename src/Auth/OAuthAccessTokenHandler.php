<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Api\Application\Service\OAuth\OAuthIssuer;
use Semitexa\Api\Application\Service\OAuth\OAuthTokens;
use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Auth\Attribute\AsAuthHandler;
use Semitexa\Auth\Domain\Contract\AuthHandlerInterface;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Lifecycle\CurrentRequestStore;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * Authenticates an OAuth access token as the member who granted it, at the one resource the grant
 * names and nowhere else, while the grant stands and the member can act.
 */
#[AsAuthHandler(priority: 51)]
final class OAuthAccessTokenHandler implements AuthHandlerInterface
{
    #[InjectAsReadonly]
    protected OAuthTokens $tokens;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    /** Both optional, as MachineAuthHandler's: with neither no token of an account authenticates. */
    #[InjectAsReadonly(optional: true)]
    protected UserProviderInterface $users;

    #[InjectAsReadonly(optional: true)]
    protected AccountAccessInterface $accounts;

    public function handle(object $payload): ?AuthResult
    {
        $carried = method_exists($payload, 'getHttpRequest') ? $payload->getHttpRequest() : null;
        $request = $carried instanceof Request ? $carried : CurrentRequestStore::get();
        $bearer = 'Bearer ' . OAuthTokens::ACCESS_PREFIX;
        $header = (string) $request?->getHeader('Authorization');
        if ($request === null || !str_starts_with($header, $bearer)) {
            return null;
        }
        $tenant = TenantContextAccess::tenantIdOrDefault(isset($this->tenantContextStore) ? $this->tenantContextStore->tryGet() : null);
        $issuer = OAuthIssuer::for($request, $tenant);
        $grant = $issuer === null ? null : $this->tokens->accessTo(substr($header, strlen('Bearer ')), $tenant, $issuer . $request->getPath(), new \DateTimeImmutable());
        if ($grant === null) {
            return AuthResult::failed('The access token is not valid here.');
        }
        $kept = $this->accounts ?? null;
        $reason = TokenAccount::whyItCannotAct($kept, $this->users ?? null, $grant->getAccountId(), $grant->getTenantId(), $grant->getCreatedAt());
        if ($reason !== null) {
            if (TokenAccount::isOver($kept, $grant->getAccountId(), $grant->getTenantId(), $grant->getCreatedAt())) {
                $this->tokens->revoke($grant, new \DateTimeImmutable());
            }

            return AuthResult::failed($reason);
        }

        // Named by its grant, which stays while its tokens are renewed.
        return AuthResult::successAsService(new MachinePrincipal(new MachineCredential(
            id: $grant->getId(),
            clientName: $grant->getClientName(),
            secretHash: '',
            scopes: [$grant->getScope()],
            tenantId: $grant->getTenantId(),
            createdAt: $grant->getCreatedAt(),
            ownerUserId: $grant->getAccountId(),
        )));
    }
}
