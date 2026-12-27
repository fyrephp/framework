<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Shared\Query;

trait SelectTestTrait
{
    public function testCount(): void
    {
        $this->insert();

        $this->assertSame(
            3,
            $this->db->select()
                ->from('test')
                ->count()
        );
    }

    public function testCountWithLimit(): void
    {
        $this->insert();

        $this->assertSame(
            1,
            $this->db->select()
                ->from('test')
                ->limit(1, 1)
                ->count()
        );
    }

    public function testToArray(): void
    {
        $this->insert();

        $this->assertArraysAreIdentical(
            [
                [
                    'id' => 1,
                    'name' => 'Test 1',
                ],
                [
                    'id' => 2,
                    'name' => 'Test 2',
                ],
                [
                    'id' => 3,
                    'name' => 'Test 3',
                ],
            ],
            $this->db->select()
                ->from('test')
                ->orderBy([
                    'id' => 'ASC',
                ])
                ->toArray()
        );
    }

    public function testUnionBranchLimit(): void
    {
        $this->insert();

        $branch = $this->db->select()
            ->from('test')
            ->orderBy(['id' => 'DESC'])
            ->limit(1);

        $query = $this->db->select()
            ->from('test')
            ->where(['id' => 1])
            ->unionAll($branch)
            ->orderBy(['id' => 'ASC']);

        $this->assertArraysAreIdentical(
            [
                ['id' => 1, 'name' => 'Test 1'],
                ['id' => 3, 'name' => 'Test 3'],
            ],
            $query->toArray()
        );

        $this->assertSame(
            1,
            $query->limit(1)->count()
        );
    }

    public function testUnionDuplicates(): void
    {
        $this->insert();

        $duplicate = $this->db->select()
            ->from('test')
            ->where(['id' => 2]);

        $this->assertSame(
            3,
            $this->db->select()
                ->from('test')
                ->union($duplicate)
                ->count()
        );

        $this->assertSame(
            4,
            $this->db->select()
                ->from('test')
                ->unionAll($duplicate)
                ->count()
        );
    }

    public function testUnionNested(): void
    {
        $this->insert();

        $branch = $this->db->select()
            ->from('test')
            ->except($this->db->select()->from('test'));

        $this->assertSame(
            3,
            $this->db->select()
                ->from('test')
                ->unionAll($branch)
                ->count()
        );
    }
}
