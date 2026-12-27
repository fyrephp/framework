<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Shared\Query;

use Fyre\DB\Exceptions\DbException;

use function array_values;

trait UpdateTestTrait
{
    public function testUpdate(): void
    {
        $this->db->insert()
            ->into('test')
            ->values([
                [
                    'name' => 'Test 1',
                ],
                [
                    'name' => 'Test 2',
                ],
            ])
            ->execute();

        $this->db->update('test')
            ->set([
                'name' => 'Test 2',
            ])
            ->where([
                'id' => 1,
            ])
            ->execute();

        $row = $this->db->select()
            ->from('test')
            ->where([
                'id' => 1,
            ])
            ->execute()
            ->first();

        $this->assertIsArray($row);
        $this->assertArraysAreIdentical(
            [
                'id' => 1,
                'name' => 'Test 2',
            ],
            $row
        );
    }

    public function testUpdateAffectedRows(): void
    {
        $this->db->insert()
            ->into('test')
            ->values([
                [
                    'name' => 'Test 1',
                ],
                [
                    'name' => 'Test 2',
                ],
            ])
            ->execute();

        $this->db->update()
            ->table('test')
            ->set([
                'name' => 'Test 3',
            ])
            ->where([
                'id' => 1,
            ])
            ->execute();

        $this->assertSame(
            1,
            $this->db->affectedRows()
        );
    }

    public function testUpdateBatch(): void
    {
        $this->db->insert()
            ->into('test')
            ->values([
                [
                    'name' => 'Test 1',
                ],
                [
                    'name' => 'Test 2',
                ],
            ])
            ->execute();

        $this->db->updateBatch('test')
            ->set([
                [
                    'id' => 1,
                    'name' => 'Test 3',
                ],
                [
                    'id' => 2,
                    'name' => 'Test 4',
                ],
            ], 'id')
            ->execute();

        $this->assertArraysAreIdentical(
            [
                [
                    'id' => 1,
                    'name' => 'Test 3',
                ],
                [
                    'id' => 2,
                    'name' => 'Test 4',
                ],
            ],
            $this->db->select()
                ->from('test')
                ->execute()
                ->all()
        );
    }

    public function testUpdateBatchAffectedRows(): void
    {
        $this->db->insert()
            ->into('test')
            ->values([
                [
                    'name' => 'Test 1',
                ],
                [
                    'name' => 'Test 2',
                ],
            ])
            ->execute();

        $this->db->updateBatch('test')
            ->set([
                [
                    'id' => 1,
                    'name' => 'Test 3',
                ],
                [
                    'id' => 2,
                    'name' => 'Test 4',
                ],
            ], 'id')
            ->execute();

        $this->assertSame(
            2,
            $this->db->affectedRows()
        );
    }

    public function testUpdateBatchCompositeKeyBindings(): void
    {
        $query = $this->db->updateBatch('test')
            ->set([
                ['id' => 1, 'tenant_id' => null, 'name' => 'First', 'score' => 5],
                ['id' => 2, 'tenant_id' => 3, 'name' => 'Second'],
            ], ['tenant_id', 'id']);

        $binder = $this->db->valueBinder();
        $query->sql($binder);

        $this->assertArraysAreIdentical(
            [
                1, 'First', 3, 2, 'Second', // CASE for name
                1, 5, // CASE for score
                1, 3, 2, // WHERE keys
            ],
            $binder->bindings() |> array_values(...)
        );
    }

    public function testUpdateBatchIncremental(): void
    {
        $query = $this->db->updateBatch('test')
            ->set([['id' => 1]], 'name')
            ->set([['id' => 2]], 'id', overwrite: true)
            ->set([['id' => 3], ['id' => 4]], 'id');

        $this->assertArraysAreIdentical(
            [
                ['id' => 2],
                ['id' => 3],
                ['id' => 4],
            ],
            $query->getData()
        );

        $this->assertSame(['id'], $query->getKeys());
    }

    public function testUpdateBatchKeys(): void
    {
        $query = $this->db->updateBatch('test')
            ->set([5 => ['id' => 1]], 'id', overwrite: true)
            ->set([['id' => 2]], 'id')
            ->set(['last' => ['id' => 3]], 'id')
            ->set(['last' => ['id' => 4]], 'id');

        $this->assertArraysAreIdentical(
            [
                ['id' => 1],
                ['id' => 2],
                'last' => ['id' => 4],
            ],
            $query->getData()
        );
    }

    public function testUpdateBatchMultipleTables(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Multiple tables are not supported for this query.');

        $this->db->updateBatch()
            ->table([
                'alt' => 'test',
                'alt2' => 'test2',
            ]);
    }

    public function testUpdateBatchSparseKeys(): void
    {
        $this->insert();

        $this->db->updateBatch('test')
            ->set([
                1 => ['id' => 1, 'name' => 'First'],
                3 => ['id' => 3, 'name' => 'Third'],
            ], 'id', overwrite: true)
            ->execute();

        $this->assertArraysAreIdentical(
            [
                ['id' => 1, 'name' => 'First'],
                ['id' => 2, 'name' => 'Test 2'],
                ['id' => 3, 'name' => 'Third'],
            ],
            $this->db->select()
                ->from('test')
                ->orderBy(['id' => 'ASC'])
                ->toArray()
        );
    }

    public function testUpdateBatchVirtualTables(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Virtual tables are not supported for this query.');

        $this->db->updateBatch()
            ->table([
                'alt' => $this->db->select()
                    ->from('test'),
            ]);
    }

    public function testUpdateVirtualTables(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Virtual tables are not supported for this query.');

        $this->db->update([
            'alt' => $this->db->select()
                ->from('test'),
        ]);
    }
}
