<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Auth\MachinePrincipal;
use Semitexa\Api\Domain\Model\MachineCredential;
use Semitexa\Core\Tool\AppAccessSubject;

/** The tools of the Apps window (semitexa/os-apps) took every key on POST /mcp for a guest, and refused what they were listed for. */
final class MachinePrincipalAppAccessTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?string, AppAccessSubject}> site it is bound to, account it acts as, site asked about, who it is */
    public static function credentials(): iterable
    {
        yield 'of the install, on a site' => [null, null, 'site-a', AppAccessSubject::owner('c-1')];
        yield 'of the install, where the site was lost' => [null, null, null, AppAccessSubject::owner('c-1')];
        yield 'of a site, there' => ['site-a', null, 'site-a', AppAccessSubject::siteCredential('site-a')];
        yield 'of a site, on another' => ['site-a', null, 'site-b', AppAccessSubject::guest()];
        yield 'of a site, on the root one' => ['site-a', null, '', AppAccessSubject::guest()];
        yield 'of a site, where the site was lost' => ['site-a', null, null, AppAccessSubject::guest()];
        yield 'of the root site, there' => ['default', null, '', AppAccessSubject::siteCredential('')];
        yield 'of the root site, on another' => ['default', null, 'site-a', AppAccessSubject::guest()];
        yield 'bound to nothing that is a site' => ['', null, '', AppAccessSubject::guest()];
        yield 'a personal token' => ['site-a', 'account-1', 'site-a', AppAccessSubject::account('account-1')];
        yield 'a personal token bound to no site is no owner' => [null, 'account-1', 'site-a', AppAccessSubject::account('account-1')];
        yield 'a token of nobody' => [null, '', 'site-a', AppAccessSubject::guest()];
    }

    #[Test]
    #[DataProvider('credentials')]
    public function a_credential_is_to_the_app_rule_what_it_is_on_mcp(?string $boundTo, ?string $account, ?string $asked, AppAccessSubject $who): void
    {
        $principal = new MachinePrincipal(new MachineCredential(id: 'c-1', clientName: 'x', secretHash: 'h', tenantId: $boundTo, ownerUserId: $account));

        // Part by part: to assertEquals() the admin of the root site ('') and nobody's (null) are one.
        self::assertSame(get_object_vars($who), get_object_vars($principal->appAccessSubject($asked)));
    }
}
