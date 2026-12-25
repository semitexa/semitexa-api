<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Repository;

use Semitexa\Api\Application\Db\MySQL\Model\OAuthGrantResourceModel;
use Semitexa\Api\Application\Db\MySQL\Model\OAuthTokenResourceModel;
use Semitexa\Api\Domain\Contract\OAuthGrantRepositoryInterface;
use Semitexa\Api\Domain\Model\OAuthGrant;
use Semitexa\Api\Domain\Model\OAuthToken;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Orm\Adapter\DatabaseAdapterInterface;
use Semitexa\Orm\Adapter\QueryResult;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Direction;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Repository\DomainRepository;

#[SatisfiesRepositoryContract(of: OAuthGrantRepositoryInterface::class)]
final class OAuthGrantRepository implements OAuthGrantRepositoryInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $grants = null;

    private ?DomainRepository $tokens = null;

    public function save(OAuthGrant $grant): void
    {
        $this->grants()->insert($grant);
    }

    public function saveToken(OAuthToken $token): void
    {
        $this->tokens()->insert($token);
    }

    public function find(string $grantId, string $tenantId): ?OAuthGrant
    {
        $grant = $this->grants()->findOneBy(['id' => $grantId, 'tenantId' => $tenantId]);

        return $grant instanceof OAuthGrant ? $grant : null;
    }

    public function findByCode(string $codeHash): ?OAuthGrant
    {
        $grant = $this->grants()->findOneBy(['codeHash' => $codeHash]);

        return $grant instanceof OAuthGrant ? $grant : null;
    }

    public function findByRefreshKey(string $refreshKeyHash, string $tenantId): ?OAuthGrant
    {
        $grant = $this->grants()->findOneBy(['refreshKeyHash' => $refreshKeyHash, 'tenantId' => $tenantId]);

        return $grant instanceof OAuthGrant ? $grant : null;
    }

    public function findStandingOf(string $accountId): array
    {
        if (trim($accountId) === '') {
            return [];
        }
        /** @var list<OAuthGrant> $grants */
        // A locking read, which needs a transaction: it also sees what was committed since the
        // caller's own transaction first read, and a plain read there does not.
        $grants = $this->orm->getTransactionManager()->run(fn (): array => $this->grants()->query()
            ->where(OAuthGrantResourceModel::column('accountId'), Operator::Equals, $accountId)
            ->whereNull(OAuthGrantResourceModel::column('revokedAt'))
            ->orderBy(OAuthGrantResourceModel::column('createdAt'), Direction::Desc)
            ->forUpdate()
            ->fetchAllAs(OAuthGrant::class, $this->orm->getMapperRegistry()));

        return $grants;
    }

    public function findToken(string $tokenHash, string $kind): ?OAuthToken
    {
        $token = $this->tokens()->findOneBy(['tokenHash' => $tokenHash, 'kind' => $kind]);

        return $token instanceof OAuthToken ? $token : null;
    }

    public function claimRefresh(string $tokenHash, \DateTimeImmutable $now): bool
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE api_oauth_tokens SET used_at = :used_at WHERE token_hash = :hash AND kind = :kind AND used_at IS NULL AND expires_at > :now',
            ['used_at' => self::utc($now), 'hash' => $tokenHash, 'kind' => OAuthToken::REFRESH, 'now' => self::utc($now)],
        )->rowCount === 1;
    }

    public function markUsed(string $grantId, \DateTimeImmutable $at): void
    {
        $this->orm->getQueryAdapter()->execute(
            'UPDATE api_oauth_grants SET last_used_at = :at WHERE id = :id',
            ['at' => self::utc($at), 'id' => Uuid7::toBytes($grantId)],
        );
    }

    public function revoke(string $grantId, \DateTimeImmutable $at): bool
    {
        return $this->orm->getQueryAdapter()->execute(
            'UPDATE api_oauth_grants SET revoked_at = :at WHERE id = :id AND revoked_at IS NULL',
            ['at' => self::utc($at), 'id' => Uuid7::toBytes($grantId)],
        )->rowCount === 1;
    }

    public function revokeAllOf(string $accountId, \DateTimeImmutable $at): void
    {
        // Again after a deadlock with a refresh, for one: nobody comes back to end them later.
        $this->orm->getTransactionManager()->runWithRetry(static fn (DatabaseAdapterInterface $db): QueryResult => $db->execute(
            'UPDATE api_oauth_grants SET revoked_at = :at WHERE account_id = :account AND revoked_at IS NULL',
            ['at' => self::utc($at), 'account' => $accountId],
        ));
    }

    public function purge(\DateTimeImmutable $expiredBefore, \DateTimeImmutable $idleSince): void
    {
        $adapter = $this->orm->getQueryAdapter();
        $adapter->execute('DELETE FROM api_oauth_tokens WHERE expires_at < :before', ['before' => self::utc($expiredBefore)]);
        $adapter->execute('DELETE FROM api_oauth_grants WHERE COALESCE(last_used_at, created_at) < :idle', ['idle' => self::utc($idleSince)]);
    }

    public function atomically(callable $work): mixed
    {
        return $this->orm->getTransactionManager()->runWithRetry(static fn (): mixed => $work());
    }

    /** As the ORM writes a DATETIME: in UTC. */
    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function grants(): DomainRepository
    {
        return $this->grants ??= $this->orm->repository(OAuthGrantResourceModel::class, OAuthGrant::class);
    }

    private function tokens(): DomainRepository
    {
        return $this->tokens ??= $this->orm->repository(OAuthTokenResourceModel::class, OAuthToken::class);
    }
}
