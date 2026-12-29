<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Api\Domain\Contract\TokenAccountAccessInterface;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;

/** The account a token acts as, asked at every use: the token can do what the account can now. */
final class TokenAccount
{
    /**
     * Why the account cannot act now; null when it can. The package that keeps the account decides, and $users only of
     * one that is none of its accounts. Fails closed: nobody to ask, no account, no site bound, or an account that does
     * not say which site it belongs to.
     *
     * @param ?\DateTimeImmutable $madeAt when the token was made: one from before its account ended them all acts no more
     */
    public static function whyItCannotAct(?AccountAccessInterface $kept, ?UserProviderInterface $users, string $accountId, ?string $boundTo, ?\DateTimeImmutable $madeAt = null): ?string
    {
        if ($boundTo === null || ($kept === null && $users === null)) {
            return 'Personal access token cannot be checked against its account.';
        }
        $may = $madeAt !== null && $kept instanceof TokenAccountAccessInterface
            ? $kept->mayActByToken($accountId, $boundTo, $madeAt)
            : $kept?->mayAct($accountId, $boundTo);
        if ($may !== null) {
            return $may ? null : 'The account of this personal access token cannot act here.';
        }
        $account = $users?->findById($accountId);
        if ($account === null) {
            return 'The account of this personal access token is no longer active.';
        }
        $site = method_exists($account, 'getTenantId') ? $account->getTenantId() : null;

        return is_string($site) && $site === $boundTo ? null : 'Personal access token is not valid for this account.';
    }

    /**
     * Whether a refused token is refused for its age alone: the account may act, and ended its tokens after this one was
     * made. It is never taken again, so whoever refused it ends it. An application whose requests are only refused renews
     * its tokens and asks for ever; one whose connection has ended is told so when it renews them, and asks the person.
     */
    public static function isOver(?AccountAccessInterface $kept, string $accountId, string $boundTo, \DateTimeImmutable $madeAt): bool
    {
        return $kept instanceof TokenAccountAccessInterface
            && $kept->mayAct($accountId, $boundTo) === true
            && $kept->mayActByToken($accountId, $boundTo, $madeAt) === false;
    }
}
