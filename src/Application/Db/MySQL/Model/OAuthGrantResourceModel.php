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

#[FromTable(name: 'api_oauth_grants')]
// One code, one grant: a replayed code finds what it granted, or takes its place (OAuthTokens).
#[Index(columns: ['code_hash'], unique: true, name: 'uniq_api_oauth_grants_code')]
#[Index(columns: ['refresh_key_hash'], unique: true, name: 'uniq_api_oauth_grants_refresh_key')]
#[Index(columns: ['account_id', 'revoked_at'], name: 'idx_api_oauth_grants_account')]
final readonly class OAuthGrantResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(name: 'code_hash', type: MySqlType::Varchar, length: 64)]
        public string $codeHash,
        #[Column(name: 'refresh_key_hash', type: MySqlType::Varchar, length: 64)]
        public string $refreshKeyHash,
        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,
        #[Column(name: 'client_id', type: MySqlType::Varchar, length: 36)]
        public string $clientId,
        #[Column(name: 'client_name', type: MySqlType::Varchar, length: 255)]
        public string $clientName,
        #[Column(name: 'account_id', type: MySqlType::Varchar, length: 64)]
        public string $accountId,
        #[Column(name: 'resource', type: MySqlType::Varchar, length: 2000)]
        public string $resource,
        #[Column(name: 'scope', type: MySqlType::Varchar, length: 255)]
        public string $scope,
        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,
        #[Column(name: 'last_used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lastUsedAt = null,
        #[Column(name: 'revoked_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $revokedAt = null,
    ) {}
}
