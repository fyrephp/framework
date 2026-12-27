<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Shared\Query;

use Fyre\DB\Exceptions\DbException;

trait UpsertTestTrait
{
    public function testUpsertBatchIncremental(): void
    {
        $query = $this->db->upsert('id')
            ->into('test')
            ->values([['id' => 1]], 'name')
            ->values([['id' => 2]], 'created', overwrite: true)
            ->values([['id' => 3], ['id' => 4]], ['modified', 'created']);

        $this->assertArraysAreIdentical(
            [
                ['id' => 2],
                ['id' => 3],
                ['id' => 4],
            ],
            $query->getValues()
        );

        $this->assertSame(['created', 'modified'], $query->getExcludeUpdateKeys());
    }

    public function testUpsertBatchKeys(): void
    {
        $query = $this->db->upsert('id')
            ->into('test')
            ->values([5 => ['id' => 1]], overwrite: true)
            ->values([['id' => 2]])
            ->values(['last' => ['id' => 3]])
            ->values(['last' => ['id' => 4]]);

        $this->assertArraysAreIdentical(
            [
                ['id' => 1],
                ['id' => 2],
                'last' => ['id' => 4],
            ],
            $query->getValues()
        );
    }

    public function testUpsertBatchNamedRows(): void
    {
        $this->insert();

        $this->db->upsert('id')
            ->into('test')
            ->values([
                'existing' => ['id' => 1, 'name' => 'Updated'],
                'new' => ['id' => 4, 'name' => 'Created'],
            ])
            ->execute();

        $this->assertArraysAreIdentical(
            [
                ['id' => 1, 'name' => 'Updated'],
                ['id' => 4, 'name' => 'Created'],
            ],
            $this->db->select()
                ->from('test')
                ->where(['id IN' => [1, 4]])
                ->orderBy(['id' => 'ASC'])
                ->toArray()
        );
    }

    public function testUpsertMultipleTables(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Multiple tables are not supported for this query.');

        $this->db->upsert(['id'])
            ->table([
                'test',
                'test2',
            ]);
    }

    public function testUpsertTableAliases(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Table aliases are not supported for this query.');

        $this->db->upsert(['id'])
            ->table([
                'alt' => 'test',
            ]);
    }

    public function testUpsertVirtualTables(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Virtual tables are not supported for this query.');

        $this->db->upsert(['id'])
            ->table([
                'alt' => $this->db->select()
                    ->from('test'),
            ]);
    }
}
