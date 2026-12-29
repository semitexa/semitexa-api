<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

/**
 * Whether an account may act, asked at each use of a token that names it. Bound by the package whose accounts tokens are
 * made for: an application with a sign-in of its own binds UserProviderInterface to its own accounts, and that provider
 * knows none of these. An application that has a say in it as well binds an implementation of its own. One that can end
 * all the tokens of an account at once implements {@see TokenAccountAccessInterface}.
 */
interface AccountAccessInterface
{
    /**
     * Whether the account may act on this site now. Null when it is none of the accounts kept here, as one that was
     * deleted no longer is: the application's UserProviderInterface is asked then, as without a binding. It may throw
     * when that cannot be read.
     */
    public function mayAct(string $accountId, string $tenantId): ?bool;
}
