<?php

declare(strict_types=1);

namespace Semitexa\Api\Domain\Contract;

/**
 * An {@see AccountAccessInterface} that also knows from when the tokens of an account count, asked in its place. A reset
 * that nobody could be told of revokes nothing, and the tokens from before it are refused here all the same, and ended
 * when they are next used. An application that binds an AccountAccessInterface of its own, or none, has no such check.
 */
interface TokenAccountAccessInterface extends AccountAccessInterface
{
    /**
     * As mayAct(), by a token that was made at $madeAt (stored to the second). An application's token is as old as the
     * person's yes to it, however often it was renewed since.
     *
     * False where mayAct() says true ends the token for good, so it is no place for a rule that passes. Null, as there:
     * none of its accounts, and the application's own provider is asked, which does not know how old the token is.
     */
    public function mayActByToken(string $accountId, string $tenantId, \DateTimeImmutable $madeAt): ?bool;
}
