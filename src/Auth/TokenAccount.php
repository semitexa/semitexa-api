<?php

declare(strict_types=1);

namespace Semitexa\Api\Auth;

use Semitexa\Api\Domain\Contract\AccountAccessInterface;
use Semitexa\Api\Domain\Contract\TokenAccountAccessInterface;
use Semitexa\Auth\Domain\Contract\UserProviderInterface;
use Semitexa\Core\Log\StaticLoggerBridge;

/** The account a token acts as, asked at every use: the token can do what the account can now. */
final class TokenAccount
{
    /**
     * Why the account cannot act now; null when it can. The package that keeps the account decides, and $users only of
     * one that is none of its accounts. Fails closed: nobody to ask, no account, no site bound, or an account that does
     * not say which site it belongs to.
     */
    public static function whyItCannotAct(?AccountAccessInterface $kept, ?UserProviderInterface $users, string $accountId, ?string $boundTo): ?string
    {
        if ($boundTo === null || ($kept === null && $users === null)) {
            return 'Personal access token cannot be checked against its account.';
        }

        return self::reason($kept?->mayAct($accountId, $boundTo), $users, $accountId, $boundTo);
    }

    /**
     * The same of a token made at $madeAt: one from before its account ended them all acts no more. Where the account may
     * act and only the age is against it, the token is never taken again, and $end ends it. An application whose requests
     * are only refused renews its tokens and asks for ever; one whose connection has ended is told so when it renews them,
     * and asks the person. The refusal stands whether or not it could be ended: the next use tries again.
     *
     * @param \Closure(): mixed $end what it gives back is not looked at
     * @param string $tokenId for the log
     */
    public static function refusal(?AccountAccessInterface $kept, ?UserProviderInterface $users, string $accountId, ?string $boundTo, \DateTimeImmutable $madeAt, \Closure $end, string $tokenId): ?string
    {
        if ($boundTo === null || !$kept instanceof TokenAccountAccessInterface) {
            return self::whyItCannotAct($kept, $users, $accountId, $boundTo);
        }
        $may = $kept->mayActByToken($accountId, $boundTo, $madeAt);
        if ($may === false && $kept->mayAct($accountId, $boundTo) === true) {
            try {
                $end();
            } catch (\Throwable $e) {
                StaticLoggerBridge::error('api', 'A token from before its account ended them all was refused, and could not be revoked.', ['token' => $tokenId, 'error' => $e->getMessage()]);
            }
        }

        return self::reason($may, $users, $accountId, $boundTo);
    }

    /** @param ?bool $may what the package that keeps the account says; null: it is none of its accounts */
    private static function reason(?bool $may, ?UserProviderInterface $users, string $accountId, string $boundTo): ?string
    {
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
}
