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

#[FromTable(name: 'api_oauth_clients')]
// Registration counts a site's clients and purges its unused ones by tenant and age.
#[Index(columns: ['tenant_id', 'created_at'], name: 'idx_api_oauth_clients_tenant_created')]
final readonly class OAuthClientResourceModel
{
    use HasColumnReferences;
    use HasRelationReferences;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        #[PrimaryKey(strategy: 'uuid')]
        #[Column(type: MySqlType::Binary, length: 16)]
        public string $id,

        #[Column(name: 'tenant_id', type: MySqlType::Varchar, length: 64)]
        public string $tenantId,

        #[Column(name: 'client_name', type: MySqlType::Varchar, length: 255, nullable: true)]
        public ?string $clientName,

        #[Column(name: 'redirect_uris_json', type: MySqlType::Json)]
        public array $redirectUris,

        #[Column(name: 'created_at', type: MySqlType::Datetime)]
        public \DateTimeImmutable $createdAt,

        #[Column(name: 'last_used_at', type: MySqlType::Datetime, nullable: true)]
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {}
}
