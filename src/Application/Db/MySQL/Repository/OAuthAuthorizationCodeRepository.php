<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Repository;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthAuthorizationCodeResourceModel;
use Semitexa\Api\Domain\Contract\OAuthAuthorizationCodeRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthAuthorizationCode;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Repository\DomainRepository;

#[SatisfiesRepositoryContract(of: OAuthAuthorizationCodeRepositoryInterface::class)]
final class OAuthAuthorizationCodeRepository implements OAuthAuthorizationCodeRepositoryInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $repository = null;

    public function save(OAuthAuthorizationCode $code): void
    {
        $this->repository()->insert($code);
    }

    public function claim(string $codeHash, string $tenantId, \DateTimeImmutable $now): ?OAuthAuthorizationCode
    {
        $at = self::utc($now);
        $claimed = $this->orm()->getQueryAdapter()->execute(
            'UPDATE api_oauth_codes SET redeemed_at = :now WHERE code_hash = :hash AND tenant_id = :tenant AND redeemed_at IS NULL AND expires_at > :now',
            ['now' => $at, 'hash' => $codeHash, 'tenant' => $tenantId],
        )->rowCount;

        return $claimed === 1 ? $this->findByHash($codeHash, $tenantId) : null;
    }

    public function findByHash(string $codeHash, string $tenantId): ?OAuthAuthorizationCode
    {
        $code = $this->repository()->findOneBy(['codeHash' => $codeHash, 'tenantId' => $tenantId]);

        return $code instanceof OAuthAuthorizationCode ? $code : null;
    }

    public function purgeExpired(\DateTimeImmutable $before): int
    {
        return $this->orm()->getQueryAdapter()->execute(
            'DELETE FROM api_oauth_codes WHERE expires_at < :before',
            ['before' => self::utc($before)],
        )->rowCount;
    }

    /**
     * As the ORM writes a DATETIME: in UTC. Compared in the caller's zone, a code from a site
     * west of UTC lived hours longer, one from the east expired at once (review, O4a).
     */
    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(OAuthAuthorizationCodeResourceModel::class, OAuthAuthorizationCode::class);
    }

    private function orm(): OrmManager
    {
        return $this->orm ?? throw new \RuntimeException('OrmManager not injected into ' . self::class . '.');
    }
}
