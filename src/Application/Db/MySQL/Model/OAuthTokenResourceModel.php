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

#[FromTable(name: 'api_oauth_tokens')]
#[Index(columns: ['token_hash'], unique: true, name: 'uniq_api_oauth_tokens_hash')]
#[Index(columns: ['grant_id'], name: 'idx_api_oauth_tokens_grant')]
#[Index(columns: ['expires_at'], name: 'idx_api_oauth_tokens_expires')]
final readonly class OAuthTokenResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,
        #[Column(name: 'grant_id', type: MySqlType::Varchar, length: 36)]
        public string $grantId,
        #[Column(name: 'kind', type: MySqlType::Varchar, length: 8)]
        public string $kind,
        #[Column(name: 'token_hash', type: MySqlType::Varchar, length: 64)]
        public string $tokenHash,
        #[Column(name: 'expires_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $expiresAt,
        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,
        #[Column(name: 'used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $usedAt = null,
    ) {}
}
