<?php

declare(strict_types=1);

namespace Semitexa\Api\Application\Db\MySQL\Model;

use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Metadata\HasColumnReferences;
use Semitexa\Orm\Metadata\HasRelationReferences;

#[FromTable(name: 'api_oauth_codes')]
// The token endpoint finds a code by its hash alone; one hash, one code.
#[Index(columns: ['code_hash'], unique: true, name: 'uniq_api_oauth_codes_hash')]
// Expired codes are purged by age.
#[Index(columns: ['expires_at'], name: 'idx_api_oauth_codes_expires')]
final readonly class OAuthAuthorizationCodeResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(name: 'code_hash', type: MySqlType::Varchar, length: 64)]
        public string $codeHash,
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,
        #[Column(name: 'client_id', type: MySqlType::Varchar, length: 36)]
        public string $clientId,
        #[Column(name: 'account_id', type: MySqlType::Varchar, length: 64)]
        public string $accountId,
        #[Column(name: 'redirect_uri', type: MySqlType::Varchar, length: 2000)]
        public string $redirectUri,
        #[Column(name: 'code_challenge', type: MySqlType::Varchar, length: 128)]
        public string $codeChallenge,
        #[Column(name: 'resource', type: MySqlType::Varchar, length: 2000)]
        public string $resource,
        #[Column(name: 'scope', type: MySqlType::Varchar, length: 255)]
        public string $scope,
        #[Column(name: 'expires_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $expiresAt,
        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,
        #[Column(name: 'redeemed_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $redeemedAt = null,
    ) {}
}
