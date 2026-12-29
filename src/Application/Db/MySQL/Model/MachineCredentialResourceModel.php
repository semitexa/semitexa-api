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

#[FromTable(name: 'api_machine_credentials')]
// An account's tokens, and its deletion's revoke, read by owner: without it that UPDATE scans
// and, under repeatable read, locks other accounts' rows (review, api#49).
#[Index(columns: ['owner_user_id', 'revoked_at'], name: 'idx_api_machine_credentials_owner')]
final readonly class MachineCredentialResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,

        #[Column(name: 'client_name', type: MySqlType::Varchar, length: 255)]
        public string $clientName,

        #[Column(name: 'secret_hash', type: MySqlType::LongText)]
        public string $secretHash,

        #[Column(name: 'scopes_json', type: MySqlType::Json)]
        public array $scopes,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $tenantId,

        #[Column(name: 'created_at', type: MySqlType::Datetime, nullable: true)]
        public \DateTimeImmutable $createdAt,

        #[Column(name: 'last_used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lastUsedAt,

        #[Column(name: 'request_count', type: MySqlType::Int)]
        public int $requestCount,

        #[Column(name: 'rotated_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $rotatedAt,

        #[Column(name: 'revoked_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $revokedAt,

        #[Column(name: 'expires_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $expiresAt = null,
        #[Column(name: 'owner_user_id', type: MySqlType::Varchar, length: 64, nullable: true)]
        public ?string $ownerUserId = null,
        #[Column(name: 'first_used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $firstUsedAt = null,
    ) {}
}
