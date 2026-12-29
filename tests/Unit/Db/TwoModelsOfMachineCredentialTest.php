<?php

declare(strict_types=1);

namespace Semitexa\Api\Tests\Unit\Db;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Application\Service\Schema\SchemaCollector;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Api\Application\Db\MySQL\Model\MachineCredentialResource;
use Semitexa\Api\Application\Db\MySQL\Model\MachineCredentialResourceModel;

/**
 * tk-orm-two-models-of-one-table-disagree: created_at was nullable by one of the two and not by the
 * other, so which of them `orm:sync` made of the table depended on the machine.
 */
final class TwoModelsOfMachineCredentialTest extends TestCase
{
    #[Test]
    public function the_two_models_of_the_table_declare_its_columns_alike(): void
    {
        $one = self::columns(MachineCredentialResource::class);
        $other = self::columns(MachineCredentialResourceModel::class);
        $shared = array_keys(array_intersect_key($one, $other));

        self::assertContains('created_at', $shared);
        foreach ($shared as $column) {
            self::assertSame($one[$column], $other[$column], $column);
        }
    }

    /**
     * @param class-string $model
     * @return array<string, array<mixed>> column => what a database has of it
     */
    private static function columns(string $model): array
    {
        $discovery = self::createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn([$model]);
        $table = (new SchemaCollector(classDiscovery: $discovery))->collect()['api_machine_credentials'] ?? self::fail('no such table');

        return array_map(
            static fn (ColumnDefinition $column): array => [$column->type->canonicalName($column->length, $column->precision, $column->scale), $column->nullable, $column->default, $column->isPrimaryKey],
            $table->getColumns(),
        );
    }
}
