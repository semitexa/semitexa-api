<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Auth\Domain\Contract\UserProviderInterface;

/** The account a token acts as, asked at every use: the token can do what the account can now. */
final class TokenAccount
{
    /**
     * Why the account cannot act now; null when it can. Fails closed: no user provider, no
     * account, no site bound, or an account that does not say which site it belongs to.
     */
    public static function whyItCannotAct(?UserProviderInterface $users, string $accountId, ?string $boundTo): ?string
    {
        if ($boundTo === null || $users === null) {
            return 'Personal access token cannot be checked against its account.';
        }
        $account = $users->findById($accountId);
        if ($account === null) {
            return 'The account of this personal access token is no longer active.';
        }
        $site = method_exists($account, 'getTenantId') ? $account->getTenantId() : null;

        return is_string($site) && $site === $boundTo ? null : 'Personal access token is not valid for this account.';
    }
}
