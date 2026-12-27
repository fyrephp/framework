<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Schema\Postgres\Table;

use Fyre\DB\Schema\ForeignKey;
use Fyre\Utility\Collection;
use InvalidArgumentException;

trait ForeignKeyTestTrait
{
    public function testForeignKey(): void
    {
        $foreignKey = $this->schema
            ->table('test_values')
            ->foreignKey('test_values_test_id');

        $this->assertInstanceOf(ForeignKey::class, $foreignKey);

        $this->assertSame(
            'test_values_test_id',
            $foreignKey->getName()
        );

        $this->assertArraysAreIdentical(
            [
                'test_id',
            ],
            $foreignKey->getColumns()
        );

        $this->assertSame(
            'test',
            $foreignKey->getReferencedTable()
        );

        $this->assertArraysAreIdentical(
            [
                'id',
            ],
            $foreignKey->getReferencedColumns()
        );

        $this->assertSame(
            'CASCADE',
            $foreignKey->getOnUpdate()
        );

        $this->assertSame(
            'CASCADE',
            $foreignKey->getOnDelete()
        );
    }

    public function testForeignKeyComposite(): void
    {
        $this->db->begin();

        try {
            $this->db->query(<<<'SQL'
                CREATE TABLE orders (
                    id INTEGER NOT NULL,
                    tenant_id INTEGER NOT NULL,
                    PRIMARY KEY (tenant_id, id)
                )
            SQL);

            $this->db->query(<<<'SQL'
                CREATE TABLE order_items (
                    id INTEGER NOT NULL,
                    order_id INTEGER NOT NULL,
                    tenant_id INTEGER NOT NULL,
                    PRIMARY KEY (id),
                    CONSTRAINT order_items_order FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id)
                )
            SQL);

            $primaryKey = $this->schema
                ->table('orders')
                ->primaryKey();

            $this->assertIsArray($primaryKey);

            $this->assertArraysAreIdentical(
                ['tenant_id', 'id'],
                $primaryKey
            );

            $foreignKey = $this->schema
                ->table('order_items')
                ->foreignKey('order_items_order');

            $this->assertArraysAreIdentical(
                ['tenant_id', 'order_id'],
                $foreignKey->getColumns()
            );

            $this->assertArraysAreIdentical(
                ['tenant_id', 'id'],
                $foreignKey->getReferencedColumns()
            );
        } finally {
            $this->db->rollback();
        }
    }

    public function testForeignKeyInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Table foreign key `test_values.invalid` does not exist.');

        $this->schema
            ->table('test_values')
            ->foreignKey('invalid');
    }

    public function testForeignKeys(): void
    {
        $foreignKeys = $this->schema
            ->table('test_values')
            ->foreignKeys();

        $this->assertInstanceOf(Collection::class, $foreignKeys);

        $this->assertArraysAreIdentical(
            [
                'test_values_test_id' => [
                    'name' => 'test_values_test_id',
                    'columns' => [
                        'test_id',
                    ],
                    'referencedTable' => 'test',
                    'referencedColumns' => [
                        'id',
                    ],
                    'onUpdate' => 'CASCADE',
                    'onDelete' => 'CASCADE',
                ],
            ],
            $foreignKeys->map(
                static fn(ForeignKey $foreignKey): array => $foreignKey->toArray()
            )->toArray()
        );
    }

    public function testHasForeignKey(): void
    {
        $this->assertTrue(
            $this->schema
                ->table('test_values')
                ->hasForeignKey('test_values_test_id')
        );
    }

    public function testHasForeignKeyInvalid(): void
    {
        $this->assertFalse(
            $this->schema
                ->table('test_values')
                ->hasForeignKey('invalid')
        );
    }
}
