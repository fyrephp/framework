<?php
declare(strict_types=1);

namespace Tests\TestCase\TestSuite\Fixture;

use Fyre\Core\Traits\DebugTrait;
use Fyre\ORM\Entity;
use Fyre\TestSuite\Fixture\Fixture;
use Fyre\TestSuite\TestCase;
use Override;
use Tests\Mock\Fixtures\ItemsAssociatedFixture;

use function class_uses;

final class FixtureTest extends TestCase
{
    use MysqlConnectionTrait;

    public function testAssociated(): void
    {
        $this->assertSame(
            'Children',
            $this->associatedFixture->associated()
        );
    }

    public function testData(): void
    {
        $data = $this->fixture->data();

        $this->assertIsArray($data);
        $this->assertArraysAreIdentical(
            [
                [
                    'name' => 'Test 1',
                ],
                [
                    'name' => 'Test 2',
                ],
            ],
            $data
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Fixture::class)
        );
    }

    public function testGetClassAlias(): void
    {
        $this->assertSame(
            'Items',
            $this->fixture->getClassAlias()
        );
    }

    public function testGetModel(): void
    {
        $this->assertSame(
            $this->modelRegistry->use('Items'),
            $this->fixture->getModel()
        );
    }

    public function testGetTables(): void
    {
        $this->assertArraysAreIdentical(
            ['items'],
            $this->nestedFixture->getTables()
        );

        $this->assertArraysAreIdentical(
            ['items', 'children'],
            $this->associatedFixture->getTables()
        );
    }

    public function testGetTablesWithNullAssociations(): void
    {
        $fixture = new class ($this->modelRegistry) extends ItemsAssociatedFixture
        {
            #[Override]
            protected array|string|null $associated = null;
        };

        $this->assertArraysAreIdentical(
            ['items', 'children'],
            $fixture->getTables()
        );
    }

    public function testRun(): void
    {
        $this->fixture->run();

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
            ],
            $this->fixture->getModel()
                ->find()
                ->all()
                ->map(static fn(Entity $item): array => $item->toArray())
                ->toArray()
        );
    }

    public function testRunAssociated(): void
    {
        $this->associatedFixture->run();

        $this->assertArraysAreIdentical(
            [
                [
                    'id' => 1,
                    'name' => 'Test 1',
                ],
            ],
            $this->associatedFixture->getModel()
                ->find()
                ->all()
                ->map(static fn(Entity $item): array => $item->toArray())
                ->toArray()
        );

        $this->assertArraysAreIdentical(
            [
                [
                    'id' => 1,
                    'item_id' => 1,
                ],
            ],
            $this->modelRegistry->use('Children')
                ->find()
                ->all()
                ->map(static fn(Entity $child): array => $child->toArray())
                ->toArray()
        );
    }

    public function testRunIgnoresRelationsWithoutAssociated(): void
    {
        $this->nestedFixture->run();

        $this->assertSame(
            1,
            $this->nestedFixture->getModel()
                ->find()
                ->count()
        );

        $this->assertSame(
            0,
            $this->modelRegistry->use('Children')
                ->find()
                ->count()
        );
    }
}
