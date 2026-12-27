<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\Handlers\Sqlite\SqliteConnection;
use Fyre\DB\Query;
use Fyre\Event\Event;
use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Exceptions\PersistenceFailedException;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\HasMany;
use Fyre\ORM\Relationships\ManyToMany;
use Fyre\ORM\RuleSet;
use Fyre\Utility\Inflector;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Mock\Entities\Item;
use Tests\Mock\Entities\Post;
use Tests\Mock\Entities\User;

use function array_column;
use function array_map;
use function range;
use function str_contains;
use function str_starts_with;

trait QueryTestTrait
{
    /**
     * @return array<string, array{int|null}>
     */
    public static function batchSizeProvider(): array
    {
        return [
            'ordered' => [null],
            'batched' => [2],
        ];
    }

    /**
     * @return array<string, array{class-string<HasMany|ManyToMany>}>
     */
    public static function deleteManyBatchCascadeProvider(): array
    {
        return [
            'has many' => [HasMany::class],
            'many to many' => [ManyToMany::class],
        ];
    }

    /**
     * @return array<string, array{(int|string)[], int, int[]}>
     */
    public static function deleteManyBatchFailureProvider(): array
    {
        return [
            'missing keys' => [[2, 1, 3, 6, 8, 7], 4, [2, 1, 3]],
            'equivalent keys' => [['01', 1, 2], 1, []],
            'repeated key' => [[1, 2, 3, 6, 6, 4], 4, [1, 2, 3]],
            'repeated across batches' => [[1, 2, 3, 2, 4, 5], 3, [1, 2, 3]],
        ];
    }

    /**
     * @return array<string, array{array<mixed>, array<mixed>, bool}>
     */
    public static function indexKeyProvider(): array
    {
        return [
            'integer string' => [[1], ['1'], true],
            'leading zero' => [[1], ['01'], false],
            'boolean' => [[1], [true], false],
            'float' => [[1], [1.0], false],
            'null' => [[null], [''], false],
            'case' => [['ABC'], ['abc'], false],
            'composite' => [[1, 2], ['1', '2'], true],
            'column order' => [[1, 2], [2, 1], false],
            'component boundaries' => [[1, 23], [12, 3], false],
            'column names' => [['id' => 1], ['user_id' => 1], true],
        ];
    }

    /**
     * @return array<string, array{int|null, bool, string[]}>
     */
    public static function saveManyBatchRuleFailureProvider(): array
    {
        return [
            'ordered' => [null, true, ['First']],
            'batched' => [3, true, []],
            'events disabled' => [3, false, []],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function saveManyOrFailProvider(): array
    {
        return [
            'afterSave' => ['failAfterSave'],
            'validation' => [''],
        ];
    }

    public function testDelete(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertTrue(
            $Items->delete($item)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteCascadeForeignKeys(): void
    {
        $this->db->enableForeignKeys();

        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Parents->hasMany('CascadeChildren', [
            'dependent' => true,
        ]);

        $parent = $Parents->newEntity(['id' => 1]);
        $child = $Children->newEntity([
            'id' => 1,
            'cascade_parent_id' => 1,
        ]);

        $this->assertTrue(
            $Parents->save($parent)
        );
        $this->assertTrue(
            $Children->save($child)
        );

        $this->assertTrue(
            $Parents->delete($parent)
        );
        $this->assertSame(
            0,
            $Parents->find()->count()
        );
        $this->assertSame(
            0,
            $Children->find()->count()
        );
    }

    public function testDeleteCascadeForeignKeysCancelled(): void
    {
        $this->db->enableForeignKeys();

        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Parents->hasMany('CascadeChildren', [
            'dependent' => true,
        ]);

        $parent = $Parents->newEntity(['id' => 1]);
        $child = $Children->newEntity([
            'id' => 1,
            'cascade_parent_id' => 1,
        ]);

        $this->assertTrue(
            $Parents->save($parent)
        );
        $this->assertTrue(
            $Children->save($child)
        );

        $Parents->getEventManager()->on('ORM.afterDelete', static function(Event $event): void {
            $event->setResult(false);
            $event->stopPropagation();
        });

        $this->assertFalse(
            $Parents->delete($parent)
        );
        $this->assertSame(
            1,
            $Parents->find()->count()
        );
        $this->assertSame(
            1,
            $Children->find()->count()
        );
    }

    public function testDeleteChangedPrimaryKey(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $items[0]->set('id', $items[1]->id);

        $caught = null;

        try {
            $Items->delete($items[0]);
        } catch (OrmException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            OrmException::class,
            $caught
        );
        $this->assertSame(
            'Primary key values for model `Items` must not be changed.',
            $caught->getMessage()
        );
        $this->assertArraysAreIdentical(
            ['Test 1', 'Test 2'],
            $Items->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->map(static fn(Entity $item): string => $item->name)
                ->toArray()
        );
        $this->assertSame(
            0,
            $this->db->getSavePointLevel()
        );
    }

    public function testDeleteChangedPrimaryKeyInCallback(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `Items` must not be changed.');

        $Items = $this->modelRegistry->use('Items');
        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $Items->getEventManager()->on('ORM.beforeDelete', static function(Event $event, Entity $entity): void {
            $entity->set('id', 10);
        });

        $Items->delete($item);
    }

    public function testDeleteIncompleteCompositePrimaryKey(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `CompositeItems` must not be null or missing.');

        $CompositeItems = $this->modelRegistry->use('CompositeItems');
        $item = $CompositeItems->newEntity([
            'tenant_id' => 1,
        ], validate: false, new: false);

        $CompositeItems->delete($item);
    }

    public function testDeleteMany(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertTrue(
            $Items->deleteMany($items)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteManyBatchCascade(): void
    {
        $this->db->enableForeignKeys();

        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');

        $Parents->hasMany('CascadeChildren', ['dependent' => true]);

        $parents = $Parents->newEntities([
            ['id' => 1, 'cascade_children' => [['id' => 1]]],
            ['id' => 2, 'cascade_children' => [['id' => 2]]],
            ['id' => 3, 'cascade_children' => [['id' => 3]]],
        ]);

        $Parents->saveManyOrFail($parents);

        $lookups = 0;
        $deleted = [];

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$lookups): void {
            if (str_contains($sql, 'CascadeChildren__id')) {
                $lookups++;
            }
        });

        $Children->getEventManager()->on('ORM.afterDelete', static function(Event $event, Entity $entity) use (&$deleted): void {
            $deleted[] = $entity->get('cascade_parent_id');
        });

        $this->assertTrue(
            $Parents->deleteManyOrFail([$parents[2], $parents[0]], batchSize: 2)
        );

        $this->assertSame(
            1,
            $lookups
        );

        $this->assertSame(
            [3, 1],
            $deleted
        );

        $this->assertSame(
            1,
            $Parents->find()->count()
        );

        $this->assertSame(
            2,
            $Children->find()->firstOrFail()->get('cascade_parent_id')
        );
    }

    public function testDeleteManyBatchCascadeFailure(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $users = $Users->newEntities([
            ['name' => 'First', 'posts' => [['title' => 'First post']]],
            ['name' => 'Second', 'posts' => [['title' => 'failBeforeDelete']]],
        ]);

        $Users->saveManyOrFail($users);

        $caught = null;

        try {
            $Users->deleteManyOrFail($users, batchSize: 2);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $users[1],
            $caught->getEntity()
        );

        $this->assertSame(
            2,
            $Users->find()->count()
        );

        $this->assertSame(
            2,
            $Posts->find()->count()
        );
    }

    public function testDeleteManyBatchCascadeStringKeys(): void
    {
        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');

        $Parents->hasMany('CascadeChildren');

        $Parents->insertQuery()
            ->values([['id' => 1], ['id' => 2]])
            ->execute();

        $Children->insertQuery()
            ->values([['id' => 1, 'cascade_parent_id' => 1]])
            ->execute();

        $parents = $Parents->newEntities([
            ['id' => '01'],
            ['id' => '02'],
        ], parse: false, new: false);

        $this->assertTrue(
            $Parents->deleteMany($parents, batchSize: 2)
        );

        $child = $Children->get(1);

        $this->assertNotNull(
            $child
        );

        $this->assertNull(
            $child->get('cascade_parent_id')
        );
    }

    /**
     * @param class-string<HasMany|ManyToMany> $className
     */
    #[DataProvider('deleteManyBatchCascadeProvider')]
    public function testDeleteManyBatchCascadeUsesUnlinkAll(string $className): void
    {
        $Parents = $this->modelRegistry->use('CascadeParents');
        $parents = $Parents->newEntities([['id' => 1], ['id' => 2], ['id' => 3]]);

        $Parents->saveManyOrFail($parents);

        $Parents->getEventManager()->on('ORM.beforeDelete', static function(Event $event, Entity $entity): void {
            if ($entity->get('id') === 1) {
                $event->setResult(true)->stopPropagation();
            }
        });

        $arguments = [
            $this->modelRegistry,
            $this->container->use(Inflector::class),
            'CascadeChildren',
            ['source' => $Parents],
        ];

        if ($className === ManyToMany::class) {
            $arguments = [$this->container, ...$arguments];
        }

        $children = $this->getMockBuilder($className)
            ->setConstructorArgs($arguments)
            ->onlyMethods(['unlinkAll'])
            ->getMock();

        $children->expects($this->once())
            ->method('unlinkAll')
            ->with([1 => $parents[1], 2 => $parents[2]])
            ->willReturn(false);

        $Parents->addRelationship($children);

        try {
            $Parents->deleteManyOrFail($parents, batchSize: 3);

            $this->fail('Expected the relationship to reject the delete.');
        } catch (PersistenceFailedException $e) {
            $this->assertSame(
                $parents[1],
                $e->getEntity()
            );
        }

        $this->assertSame(
            3,
            $Parents->find()->count()
        );
    }

    public function testDeleteManyBatchCompositeKeys(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $items = $CompositeItems->newEntities([
            ['tenant_id' => 1, 'id' => 1, 'name' => 'First'],
            ['tenant_id' => 2, 'id' => 2, 'name' => 'Second'],
            ['tenant_id' => 1, 'id' => 2, 'name' => 'Keep'],
            ['tenant_id' => 2, 'id' => 1, 'name' => 'Last'],
        ]);

        $CompositeItems->saveManyOrFail($items);

        $deletes = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$deletes): void {
            if (str_starts_with($sql, 'DELETE')) {
                $deletes++;
            }
        });

        $this->assertTrue(
            $CompositeItems->deleteMany([$items[3], $items[1], $items[0]], batchSize: 3)
        );

        $this->assertSame(
            1,
            $deletes
        );

        $this->assertSame(
            1,
            $CompositeItems->find()->count()
        );

        $this->assertSame(
            'Keep',
            $CompositeItems->get([1, 2])?->get('name')
        );
    }

    /**
     * @param (int|string)[] $ids The primary keys to delete.
     * @param int[] $expected The IDs from completed batches.
     */
    #[DataProvider('deleteManyBatchFailureProvider')]
    public function testDeleteManyBatchFailure(array $ids, int $failedIndex, array $expected): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rows = range(1, 6)
            |> array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Item '.$id], ?);

        $Items->insertQuery()
            ->values($rows)
            ->execute();

        $items = array_map(static fn(int|string $id): array => ['id' => $id], $ids)
            |> $Items->newEntities(?, parse: false, new: false);

        $deleted = [];

        $Items->getEventManager()->on('ORM.afterDelete', static function(Event $event, Item $entity) use (&$deleted): void {
            $deleted[] = $entity->id;
        });

        $caught = null;

        try {
            $Items->deleteManyOrFail($items, batchSize: 3);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            'Failed to delete entities for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            $items[$failedIndex],
            $caught->getEntity()
        );

        $this->assertSame(
            $expected,
            $deleted
        );

        $this->assertSame(
            6,
            $Items->find()->count()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testDeleteManyBatchParameterLimit(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $items = range(1, 251)
            |> array_map(static fn(int $id): array => [
                'tenant_id' => $id,
                'id' => 42,
                'name' => 'Item '.$id,
            ], ?)
            |> $CompositeItems->newEntities(...);

        $CompositeItems->saveManyOrFail($items, batchSize: 250);

        $deletes = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$deletes): void {
            if (str_starts_with($sql, 'DELETE')) {
                $deletes++;
            }
        });

        $this->assertTrue(
            $CompositeItems->deleteManyOrFail($items, events: false, batchSize: 500)
        );

        $this->assertSame(
            2,
            $deletes
        );

        $this->assertSame(
            0,
            $CompositeItems->find()->count()
        );
    }

    public function testDeleteManyBatchRespectsDeleteAll(): void
    {
        $Items = $this->modelRegistry->use('CustomItems');
        $items = $Items->newEntities([['id' => 1], ['id' => 2]]);

        $Items->saveManyOrFail($items);

        $this->assertFalse(
            $Items->deleteMany($items, batchSize: 2)
        );

        $this->assertSame(
            2,
            $Items->find()->count()
        );
    }

    public function testDeleteManyBatchSizeInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Batch size must be greater than zero.');

        $Items = $this->modelRegistry->use('Items');

        $Items->deleteMany([], batchSize: 0);
    }

    #[DataProvider('batchSizeProvider')]
    public function testDeleteManyCascadeForeignKeys(int|null $batchSize): void
    {
        $this->db->enableForeignKeys();

        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Parents->hasMany('CascadeChildren', [
            'dependent' => true,
        ]);

        $parents = $Parents->newEntities([
            ['id' => 1],
            ['id' => 2],
            ['id' => 3],
        ]);
        $children = $Children->newEntities([
            ['id' => 1, 'cascade_parent_id' => 1],
            ['id' => 2, 'cascade_parent_id' => 2],
            ['id' => 3, 'cascade_parent_id' => 3],
        ]);

        $this->assertTrue(
            $Parents->saveMany($parents)
        );
        $this->assertTrue(
            $Children->saveMany($children)
        );

        $this->assertTrue(
            $Parents->deleteMany([$parents[0], $parents[1]], batchSize: $batchSize)
        );
        $this->assertSame(
            1,
            $Parents->find()->count()
        );
        $this->assertSame(
            1,
            $Children->find()->count()
        );
        $this->assertTrue(
            $Children->exists(['id' => 3, 'cascade_parent_id' => 3])
        );
    }

    #[DataProvider('batchSizeProvider')]
    public function testDeleteManyCascadeWithoutEvents(int|null $batchSize): void
    {
        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Parents->hasMany('CascadeChildren', ['dependent' => false]);

        $parents = $Parents->newEntities([['id' => 1], ['id' => 2]]);
        $children = $Children->newEntities([
            ['id' => 1, 'cascade_parent_id' => 1],
            ['id' => 2, 'cascade_parent_id' => 2],
        ]);

        $Parents->saveManyOrFail($parents);
        $Children->saveManyOrFail($children);

        $Children->getEventManager()->on('ORM.beforeSave', function(): void {
            $this->fail('Unlinking children must respect the events option.');
        });

        $Parents->deleteManyOrFail($parents, events: false, batchSize: $batchSize);

        $this->assertSame(
            [null, null],
            $Children->find()->all()->extract('cascade_parent_id')->toList()
        );
    }

    public function testDeleteManyChangedCompositePrimaryKey(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');
        $items = $CompositeItems->newEntities([
            [
                'tenant_id' => 1,
                'id' => 1,
                'name' => 'Test 1',
            ],
            [
                'tenant_id' => 2,
                'id' => 1,
                'name' => 'Test 2',
            ],
            [
                'tenant_id' => 3,
                'id' => 1,
                'name' => 'Test 3',
            ],
        ]);

        $this->assertTrue(
            $CompositeItems->saveMany($items)
        );

        $items[1]->set('tenant_id', 3);

        $caught = null;

        try {
            $CompositeItems->deleteMany([$items[0], $items[1]]);
        } catch (OrmException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            OrmException::class,
            $caught
        );
        $this->assertArraysAreIdentical(
            ['Test 1', 'Test 2', 'Test 3'],
            $CompositeItems->find(orderBy: ['tenant_id' => 'ASC'])
                ->all()
                ->map(static fn(Entity $item): string => $item->get('name'))
                ->toArray()
        );
        $this->assertSame(
            0,
            $this->db->getSavePointLevel()
        );
    }

    public function testDeleteManyEmpty(): void
    {
        $this->assertTrue(
            $this->modelRegistry->use('Items')->deleteMany([])
        );
    }

    public function testDeleteManyGeneratorDuplicateKeys(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $generator = static function() use ($items): Generator {
            yield from [$items[0]];
            yield from [$items[1]];
        };

        $this->assertTrue(
            $Items->deleteMany($generator())
        );
        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteManyKeyedSingle(): void
    {
        $Items = $this->modelRegistry->use('Items');

        foreach ([1, 'item'] as $key) {
            $item = $Items->newEntity([
                'name' => 'Test',
            ]);

            $this->assertTrue(
                $Items->save($item)
            );

            $this->assertTrue(
                $Items->deleteMany([$key => $item])
            );

            $this->assertSame(
                0,
                $Items->find()->count()
            );
        }
    }

    public function testDeleteManyOrFail(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertTrue(
            $Items->deleteManyOrFail($items)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteManyOrFailOptions(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'failBeforeDelete',
            ],
            [
                'name' => 'failAfterDelete',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertTrue(
            $Items->deleteManyOrFail($items, events: false)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteManyOrFailRollback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test',
            ],
            [
                'name' => 'failAfterDelete',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $caught = null;

        try {
            $Items->deleteManyOrFail($items);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $items[1],
            $caught->getEntity()
        );

        $this->assertSame(
            'Failed to delete entities for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            2,
            $Items->find()->count()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testDeleteManyOrFailSingle(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'id' => 999,
            'name' => 'Test',
        ]);

        $caught = null;

        try {
            $Items->deleteManyOrFail([$item]);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $item,
            $caught->getEntity()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testDeleteNonDependentForeignKeys(): void
    {
        $this->db->enableForeignKeys();

        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Parents->hasMany('CascadeChildren', [
            'dependent' => false,
        ]);

        $parent = $Parents->newEntity(['id' => 1]);
        $child = $Children->newEntity([
            'id' => 1,
            'cascade_parent_id' => 1,
        ]);

        $this->assertTrue(
            $Parents->save($parent)
        );
        $this->assertTrue(
            $Children->save($child)
        );

        $this->assertTrue(
            $Parents->delete($parent)
        );
        $this->assertSame(
            0,
            $Parents->find()->count()
        );

        $child = $Children->get(1);

        $this->assertInstanceOf(
            Entity::class,
            $child
        );
        $this->assertNull(
            $child->get('cascade_parent_id')
        );
    }

    public function testDeleteOrFail(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertTrue(
            $Items->deleteOrFail($item)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteOrFailOptions(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'failBeforeDelete',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertTrue(
            $Items->deleteOrFail($item, events: false)
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testDeleteOrFailRollback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'failAfterDelete',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $caught = null;

        try {
            $Items->deleteOrFail($item);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $item,
            $caught->getEntity()
        );

        $this->assertSame(
            'Failed to delete entity for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            1,
            $Items->find()->count()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testDeleteRestoredPrimaryKeyInCallback(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $id = $items[0]->id;
        $items[0]->set('id', $items[1]->id);

        $Items->getEventManager()->on('ORM.beforeDelete', static function(Event $event, Entity $entity) use ($id): void {
            $entity->set('id', $id);
        });

        $this->assertTrue(
            $Items->delete($items[0])
        );
        $this->assertArraysAreIdentical(
            ['Test 2'],
            $Items->find()
                ->all()
                ->map(static fn(Entity $item): string => $item->name)
                ->toArray()
        );
    }

    public function testExists(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertTrue(
            $Items->exists(['name' => 'Test'])
        );
    }

    public function testExistsNotExists(): void
    {
        $this->assertFalse(
            $this->modelRegistry->use('Items')->exists(['name' => 'Test'])
        );
    }

    public function testFindAutoFields(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item = $Items->get(1, autoFields: false);

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertArraysAreIdentical(
            [
                'id' => 1,
            ],
            $item->toArray()
        );
    }

    public function testFindCountTriggersBeforeFindOnce(): void
    {
        $count = 0;
        $Items = $this->modelRegistry->use('Items');

        $Items->getEventManager()->on('ORM.beforeFind', static function() use (&$count): void {
            $count++;
        });

        $Items->find()->count();

        $this->assertSame(
            1,
            $count
        );
    }

    public function testGet(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $item = $Items->get(
            2,
            conditions: static fn(Query $query): ConditionExpression => $query->expr()
                ->eq('Items.name', 'Test 2')
        );

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            2,
            $item->id
        );
    }

    public function testGetIncompleteCompositePrimaryKey(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `CompositeItems` must not be null or missing.');

        $this->modelRegistry->use('CompositeItems')->get([1]);
    }

    public function testGetInvalid(): void
    {
        $this->assertNull(
            $this->modelRegistry->use('Items')->get(1)
        );
    }

    /**
     * @param array<mixed> $left
     * @param array<mixed> $right
     */
    #[DataProvider('indexKeyProvider')]
    public function testIndexKey(array $left, array $right, bool $expected): void
    {
        $this->assertSame(
            $expected,
            Model::indexKey($left) === Model::indexKey($right)
        );
    }

    public function testInsert(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertSame(
            1,
            $item->id
        );

        $this->assertFalse(
            $item->isNew()
        );

        $this->assertFalse(
            $item->isDirty()
        );
    }

    public function testInsertMany(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [1, 2],
            array_map(
                static fn(Item $item): int|null => $item->id,
                $items
            )
        );

        $this->assertFalse(
            $items[0]->isNew()
        );

        $this->assertFalse(
            $items[1]->isNew()
        );

        $this->assertFalse(
            $items[0]->isDirty()
        );

        $this->assertFalse(
            $items[1]->isDirty()
        );
    }

    public function testInsertManyBatch(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $data = [];

        for ($i = 0; $i < 1000; $i++) {
            $data[] = [
                'name' => 'Test '.($i + 1),
            ];
        }

        $items = $Items->newEntities($data);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            range(1, 1000),
            array_map(
                static fn(Item $item): int|null => $item->id,
                $items
            )
        );
    }

    public function testInsertManyChecksExactCompositePrimaryKeys(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $CompositeItems->insertQuery()
            ->values([[
                'tenant_id' => 1,
                'id' => 1,
                'name' => 'Existing',
            ]])
            ->execute();

        $items = $CompositeItems->newEntities([
            [
                'tenant_id' => 1,
                'id' => 1,
                'name' => 'Updated',
            ],
            [
                'tenant_id' => 1,
                'id' => 2,
                'name' => 'New',
            ],
        ], validate: false);

        $this->assertTrue(
            $CompositeItems->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [
                [
                    'tenant_id' => 1,
                    'id' => 1,
                    'name' => 'Updated',
                ],
                [
                    'tenant_id' => 1,
                    'id' => 2,
                    'name' => 'New',
                ],
            ],
            array_map(
                static fn(Entity $item): array => $item->toArray(),
                $CompositeItems->find(orderBy: [
                    'tenant_id' => 'ASC',
                    'id' => 'ASC',
                ])->toArray()
            )
        );
    }

    public function testResolveRouteBinding(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $item = $Items->resolveRouteBinding(2, 'id');

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            2,
            $item->id
        );
    }

    public function testResolveRouteBindingInvalid(): void
    {
        $this->assertNull(
            $this->modelRegistry->use('Items')->resolveRouteBinding(1, 'id')
        );
    }

    public function testResolveRouteBindingMorphAlias(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $Notes->removeRelationship('Subject')
            ->morphTo('Items', [
                'types' => ['item' => 'Items', 'post' => 'Posts'],
                'typeField' => 'subject_type',
                'foreignKey' => 'subject_id',
            ]);

        $Notes->insertQuery()
            ->values([
                ['id' => 1, 'subject_type' => 'item', 'subject_id' => 42],
                ['id' => 2, 'subject_type' => 'post', 'subject_id' => 42],
            ])
            ->execute();

        $item = $Items->newEntity(['id' => 42]);

        $this->assertNotNull(
            $Notes->resolveRouteBinding(1, 'id', $item)
        );

        $this->assertNull(
            $Notes->resolveRouteBinding(2, 'id', $item)
        );
    }

    public function testResolveRouteBindingMorphParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');
        $Posts = $this->modelRegistry->use('Posts');

        $item = $Items->newEntity(['id' => 42, 'name' => 'Item']);
        $post = $Posts->newEntity(['id' => 42, 'title' => 'Post']);

        $Notes->insertQuery()
            ->values([
                ['id' => 1, 'subject_type' => 'item', 'subject_id' => 42],
            ])
            ->execute();

        $this->assertNotNull(
            $Notes->resolveRouteBinding(1, 'id', $item)
        );

        $this->assertNull(
            $Notes->resolveRouteBinding(1, 'id', $post)
        );
    }

    public function testResolveRouteBindingParent(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $user = $Users->newEntity([
            'name' => 'Test',
            'posts' => [
                [
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                ],
                [
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                ],
            ],
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $user = $Users->resolveRouteBinding(1, 'id');

        $this->assertInstanceOf(
            User::class,
            $user
        );

        $item = $Posts->resolveRouteBinding(2, 'id', $user);

        $this->assertInstanceOf(
            Post::class,
            $item
        );

        $this->assertSame(
            2,
            $item->id
        );
    }

    public function testResolveRouteBindingParentInvalid(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $user = $Users->newEntity([
            'name' => 'Test',
            'posts' => [
                [
                    'title' => 'Test 1',
                    'content' => 'This is the content.',
                ],
                [
                    'title' => 'Test 2',
                    'content' => 'This is the content.',
                ],
            ],
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $user = $Users->newEntity([
            'name' => 'Test 2',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $user = $Users->resolveRouteBinding(2, 'id');
        $item = $Posts->resolveRouteBinding(2, 'id', $user);

        $this->assertNull($item);
    }

    public function testSaveManyAfterFilteringCleanEntity(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $cleanItem = $Items->newEntity([
            'name' => 'Existing',
        ]);

        $this->assertTrue(
            $Items->save($cleanItem)
        );

        $newItem = $Items->newEntity([
            'name' => 'New',
        ]);

        $this->assertTrue(
            $Items->saveMany([$cleanItem, $newItem])
        );

        $this->assertSame(
            2,
            $Items->find()->count()
        );

        $this->assertTrue(
            $Items->exists(['name' => 'New'])
        );
    }

    public function testSaveManyBatchCancelled(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'));

        $posts = $Posts->newEntities([
            ['title' => 'First'],
            ['title' => 'failAfterRules'],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertSame(
            0,
            $Posts->find()->count()
        );

        $this->assertNull(
            $posts[0]->id
        );
    }

    public function testSaveManyBatchChildFailure(): void
    {
        $Users = $this->modelRegistry->use('Users');

        $users = $Users->newEntities([
            [
                'name' => 'First',
                'posts' => [['title' => 'Valid']],
            ],
            [
                'name' => 'Second',
                'posts' => [['title' => 'failRules']],
            ],
        ]);

        $saved = [];

        $Users->getEventManager()->on('ORM.afterSave', static function(Event $event, User $entity) use (&$saved): void {
            $saved[] = $entity->name;
        });

        $this->assertFalse(
            $Users->saveMany($users, batchSize: 2)
        );

        $this->assertSame(
            [],
            $saved
        );

        $this->assertSame(
            0,
            $Users->find()->count()
        );

        $this->assertSame(
            0,
            $this->modelRegistry->use('Posts')->find()->count()
        );
    }

    public function testSaveManyBatchCompositeUpdates(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $items = $CompositeItems->newEntities([
            ['tenant_id' => 1, 'id' => 42, 'name' => 'First'],
            ['tenant_id' => 2, 'id' => 42, 'name' => 'Second'],
        ]);

        $CompositeItems->saveManyOrFail($items, batchSize: 2);

        $items[0]->set('name', 'Updated');
        $items[1]->set('name', null);

        $updates = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$updates): void {
            if (str_starts_with($sql, 'UPDATE')) {
                $updates++;
            }
        });

        $this->assertTrue(
            $CompositeItems->saveMany($items, batchSize: 2)
        );

        $this->assertSame(
            1,
            $updates
        );

        $this->assertSame(
            ['Updated', null],
            $CompositeItems->find(orderBy: ['tenant_id' => 'ASC'])
                ->all()
                ->extract('name')
                ->toList()
        );

        $this->assertFalse(
            $items[0]->isDirty()
        );

        $this->assertFalse(
            $items[1]->isDirty()
        );
    }

    public function testSaveManyBatchGeneratedIds(): void
    {
        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');

        $Parents->hasMany('CascadeChildren', ['batchSize' => 2]);

        $parents = $Parents->newEntities([
            ['code' => 'B', 'cascade_children' => [['id' => 1], ['id' => 2]]],
            ['code' => 'A', 'cascade_children' => [['id' => 3]]],
            ['code' => null],
            ['code' => null],
        ]);

        $inserts = 0;
        $saved = [];

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'INSERT')) {
                $inserts++;
            }
        });

        $Children->getEventManager()->on('ORM.afterSave', static function(Event $event, Entity $entity) use (&$saved): void {
            $saved[] = $entity->get('cascade_parent_id');
        });

        $this->assertTrue(
            $Parents->saveManyOrFail($parents, batchSize: 4)
        );

        $this->assertSame(
            5,
            $inserts
        );

        $first = $parents[0]->get('id') |> $Parents->get(...);
        $second = $parents[1]->get('id') |> $Parents->get(...);

        $this->assertSame(
            'B',
            $first?->get('code')
        );

        $this->assertSame(
            'A',
            $second?->get('code')
        );

        $this->assertNotSame(
            $parents[2]->get('id'),
            $parents[3]->get('id')
        );

        $this->assertSame(
            [$parents[0]->get('id'), $parents[0]->get('id'), $parents[1]->get('id')],
            $saved
        );
    }

    public function testSaveManyBatchInsertColumns(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $notes = $Notes->newEntities([
            ['id' => 1, 'name' => 'First'],
            ['id' => 2, 'name' => 'Second'],
            ['id' => 3, 'name' => 'Third', 'tenant_id' => 2],
            ['id' => 4, 'name' => 'Fourth', 'tenant_id' => 3],
        ]);

        $inserts = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'INSERT')) {
                $inserts++;
            }
        });

        $this->assertTrue(
            $Notes->saveMany($notes, checkRules: false, batchSize: 4)
        );

        $this->assertSame(
            2,
            $inserts
        );

        $this->assertSame(
            [1, 1, 2, 3],
            $Notes->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->extract('tenant_id')
                ->toList()
        );

        foreach ($notes as $note) {
            $this->assertFalse(
                $note->isNew()
            );

            $this->assertFalse(
                $note->isDirty()
            );

            $this->assertSame(
                'Notes',
                $note->getModelAlias()
            );
        }
    }

    public function testSaveManyBatchMixedWrites(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([
                ['id' => 1, 'name' => 'Existing'],
                ['id' => 2, 'name' => 'Other'],
            ])
            ->execute();

        $items = $Items->newEntities([
            ['id' => 1, 'name' => 'First'],
            ['id' => 2, 'name' => 'Second'],
            ['id' => 1, 'name' => 'Last'],
            ['id' => 3, 'name' => 'New'],
            ['id' => 4, 'name' => 'Another'],
        ]);

        $writes = [];

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$writes): void {
            if (str_starts_with($sql, 'UPDATE')) {
                $writes[] = 'update';
            } else if (str_starts_with($sql, 'INSERT')) {
                $writes[] = 'insert';
            }
        });

        $this->assertTrue(
            $Items->saveMany($items, batchSize: 5)
        );

        $this->assertSame(
            ['update', 'update', 'insert'],
            $writes
        );

        $this->assertSame(
            ['Last', 'Second', 'New', 'Another'],
            $Items->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->extract('name')
                ->toList()
        );
    }

    public function testSaveManyBatchParameterLimits(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $sqlite = $this->db instanceof SqliteConnection;

        $items = range(1, 500)
            |> array_map(static fn(int $id): array => [
                'id' => $id,
                'name' => 'Item '.$id,
            ], ?)
            |> $Items->newEntities(...);

        $inserts = 0;
        $updates = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$inserts, &$updates): void {
            if (str_starts_with($sql, 'INSERT')) {
                $inserts++;
            } else if (str_starts_with($sql, 'UPDATE')) {
                $updates++;
            }
        });

        $Items->saveManyOrFail($items, events: false, batchSize: 500);

        $this->assertSame(
            $sqlite ? 4 : 2,
            $inserts
        );

        foreach ($items as $item) {
            $item->name = 'Updated';
        }

        $Items->saveManyOrFail($items, events: false, batchSize: 500);

        $this->assertSame(
            $sqlite ? 6 : 2,
            $updates
        );

        $this->assertSame(
            500,
            $Items->find(conditions: ['name' => 'Updated'])->count()
        );
    }

    public function testSaveManyBatchRespectsUpdateAll(): void
    {
        $Items = $this->modelRegistry->use('CustomItems');
        $items = $Items->newEntities([['id' => 1], ['id' => 2], ['id' => 3]]);

        $Items->saveManyOrFail($items);

        foreach ($items as $item) {
            $item->set('name', 'updated');
        }

        $Items->saveManyOrFail($items, batchSize: 2);

        $names = $Items->find()
            ->toArray()
            |> array_column(?, 'name');

        $this->assertSame(
            ['UPDATED', 'UPDATED', 'UPDATED'],
            $names
        );
    }

    /**
     * @param string[] $expected The names passed to afterRules.
     */
    #[DataProvider('saveManyBatchRuleFailureProvider')]
    public function testSaveManyBatchRuleFailureOrder(int|null $batchSize, bool $events, array $expected): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->getRules()
            ->add(static fn(Item $entity): bool => $entity->name !== 'Third')
            ->add(static fn(Item $entity): bool => $entity->name !== 'Second');

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
            ['name' => 'Third'],
        ]);

        $checked = [];

        $Items->getEventManager()->on('ORM.afterRules', static function(Event $event, Item $entity) use (&$checked): void {
            $checked[] = $entity->name;
        });

        $caught = null;

        try {
            $Items->saveManyOrFail($items, events: $events, batchSize: $batchSize);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $items[1],
            $caught->getEntity()
        );

        $this->assertSame(
            'Failed to save entities for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            $expected,
            $checked
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testSaveManyBatchSizeInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Batch size must be greater than zero.');

        $Posts = $this->modelRegistry->use('Posts');

        $Posts->saveMany([], batchSize: 0);
    }

    public function testSaveManyBatchSizeOne(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'))
            ->add(static function(Post $entity) use ($Posts): bool {
                return $entity->title === 'First' || $Posts->exists(['title' => 'First']);
            });

        $posts = $Posts->newEntities([
            ['title' => 'First'],
            ['title' => 'Second'],
        ]);

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 1)
        );
    }

    public function testSaveManyBatchStringKeys(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([['id' => 1, 'name' => 'Existing']])
            ->execute();

        $items = $Items->newEntities([
            ['id' => '01', 'name' => 'First'],
            ['id' => 1, 'name' => 'Last'],
        ], parse: false, new: false);

        $Items->saveManyOrFail($items, batchSize: 2);

        $this->assertSame(
            'Last',
            $Items->get(1)?->name
        );
    }

    public function testSaveManyBatchUpdateColumns(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $posts = $Posts->newEntities([
            ['title' => 'First', 'user_id' => 1],
            ['title' => 'Second', 'user_id' => 2],
            ['title' => 'Third', 'user_id' => 3],
        ]);

        $Posts->saveManyOrFail($posts, batchSize: 3);

        $posts[0]->set('user_id', 4);
        $posts[1]->set('user_id', null);
        $posts[2]->set('title', 'Updated');

        $updates = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$updates): void {
            if (str_starts_with($sql, 'UPDATE')) {
                $updates++;
            }
        });

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 3)
        );

        $this->assertSame(
            2,
            $updates
        );

        $stored = $Posts->find(orderBy: ['id' => 'ASC'])->all();

        $this->assertSame(
            [4, null, 3],
            $stored->extract('user_id')->toList()
        );

        $this->assertSame(
            ['First', 'Second', 'Updated'],
            $stored->extract('title')->toList()
        );
    }

    public function testSaveManyBatchUpdateMissingAndUnchanged(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
        ]);

        $Items->saveManyOrFail($items);

        $Items->deleteAll(['id' => $items[1]->id]);

        $items[0]->setDirty('name');
        $items[1]->set('name', 'Missing');

        $this->assertTrue(
            $Items->saveMany($items, batchSize: 2)
        );

        $this->assertSame(
            ['First'],
            $Items->find()->all()->extract('name')->toList()
        );

        $this->assertFalse(
            $items[0]->isDirty()
        );

        $this->assertFalse(
            $items[1]->isDirty()
        );
    }

    #[DataProvider('batchSizeProvider')]
    public function testSaveManyChangedPrimaryKeyAfterCheckExists(int|null $batchSize): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `Items` must not be changed.');

        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([
                ['id' => 1, 'name' => 'First'],
                ['id' => 2, 'name' => 'Second'],
            ])
            ->execute();

        $items = $Items->newEntities([
            ['id' => 1, 'name' => 'Updated first'],
            ['id' => 2, 'name' => 'Updated second'],
        ]);

        $Items->getEventManager()->on('ORM.beforeSave', static function(Event $event, Item $entity): void {
            if ($entity->id === 1) {
                $entity->set('id', 10);
            }
        });

        $Items->saveMany($items, batchSize: $batchSize);
    }

    public function testSaveManyChecksCompositeKeysInBatches(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $CompositeItems->insertQuery()
            ->values([
                ['tenant_id' => 1, 'id' => 42, 'name' => 'First'],
                ['tenant_id' => 251, 'id' => 42, 'name' => 'Last'],
            ])
            ->execute();

        $items = range(1, 251)
            |> array_map(static fn(int $tenantId): array => [
                'id' => 42,
                'tenant_id' => $tenantId,
                'name' => 'Updated',
            ], ?)
            |> $CompositeItems->newEntities(...);

        $items[] = $CompositeItems->newEntity([
            'tenant_id' => 1,
            'id' => 42,
            'name' => 'Repeated',
        ]);

        $queries = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$queries): void {
            if (str_contains($sql, 'CompositeItems__tenant_id')) {
                $queries++;
            }
        });

        $this->assertTrue(
            $CompositeItems->saveMany($items)
        );

        $this->assertSame(
            2,
            $queries
        );

        $this->assertSame(
            250,
            $CompositeItems->find(conditions: ['name' => 'Updated'])->count()
        );

        $this->assertSame(
            'Repeated',
            $CompositeItems->get([1, 42])?->get('name')
        );
    }

    public function testSaveManyChecksRepeatedPrimaryKeys(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([['id' => 1, 'name' => 'Existing']])
            ->execute();

        $items = $Items->newEntities([
            ['id' => '1', 'name' => 'First'],
            ['id' => 2, 'name' => 'New'],
            ['id' => 1, 'name' => 'Last'],
        ], parse: false);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertSame(
            ['Last', 'New'],
            $Items->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->map(static fn(Item $item): string => $item->name)
                ->toArray()
        );
    }

    public function testSaveManyErrors(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $items[1]->setError('name', 'Invalid value.');

        $this->assertFalse(
            $Items->saveMany($items)
        );
    }

    public function testSaveManyGeneratorDuplicateKeys(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
        ]);

        $generator = static function() use ($items): Generator {
            yield from [$items[0]];
            yield from [$items[1]];
        };

        $this->assertTrue(
            $Items->saveMany($generator())
        );
        $this->assertSame(
            ['First', 'Second'],
            $Items->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->map(static fn(Entity $item): string => $item->name)
                ->toArray()
        );
    }

    public function testSaveManyKeyedSingle(): void
    {
        $Items = $this->modelRegistry->use('Items');

        foreach ([1, 'item'] as $key) {
            $item = $Items->newEntity([
                'name' => 'Test '.$key,
            ]);

            $this->assertTrue(
                $Items->saveMany([$key => $item])
            );

            $this->assertTrue(
                $Items->exists(['name' => 'Test '.$key])
            );
        }
    }

    public function testSaveManyOrFail(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveManyOrFail($items)
        );

        $this->assertSame(
            2,
            $Items->find()->count()
        );

        $this->assertFalse(
            $items[0]->isNew()
        );

        $this->assertFalse(
            $items[1]->isNew()
        );
    }

    public function testSaveManyOrFailAfterFilteringCleanEntity(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $unchanged = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($unchanged)
        );

        $item = $Items->newEntity([
            'name' => '',
        ]);

        $caught = null;

        try {
            $Items->saveManyOrFail([$unchanged, $item]);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $item,
            $caught->getEntity()
        );

        $this->assertSame(
            1,
            $Items->find()->count()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    #[DataProvider('saveManyOrFailProvider')]
    public function testSaveManyOrFailFailure(string $name): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test',
            ],
            [
                'name' => $name,
            ],
        ]);

        $caught = null;

        try {
            $Items->saveManyOrFail($items);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $items[1],
            $caught->getEntity()
        );

        $this->assertSame(
            'Failed to save entities for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );

        $this->assertNull(
            $items[0]->id
        );

        $this->assertNull(
            $items[1]->id
        );

        $this->assertTrue(
            $items[0]->isNew()
        );

        $this->assertTrue(
            $items[1]->isNew()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testSaveManyOrFailOptions(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'failRules',
            ],
            [
                'name' => 'failRules',
            ],
        ]);

        $this->assertTrue(
            $Items->saveManyOrFail($items, checkRules: false, clean: false)
        );

        $this->assertSame(
            2,
            $Items->find()->count()
        );

        $this->assertTrue(
            $items[0]->isDirty()
        );

        $this->assertTrue(
            $items[1]->isDirty()
        );
    }

    public function testSaveOrFail(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->saveOrFail($item)
        );

        $this->assertSame(
            1,
            $Items->find()->count()
        );

        $this->assertFalse(
            $item->isNew()
        );

        $this->assertFalse(
            $item->isDirty()
        );
    }

    public function testSaveOrFailException(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $exception = new RuntimeException('Save callback failed.');

        $Items->getEventManager()->on('ORM.beforeSave', static function() use ($exception): void {
            throw $exception;
        });

        $caught = null;

        try {
            $Items->saveOrFail($item);
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame(
            $exception,
            $caught
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testSaveOrFailOptions(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'failRules',
        ]);

        $this->assertTrue(
            $Items->saveOrFail($item, checkRules: false, clean: false)
        );

        $this->assertSame(
            1,
            $Items->find()->count()
        );

        $this->assertTrue(
            $item->isDirty()
        );
    }

    public function testSaveOrFailRollback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'failAfterSave',
        ]);

        $caught = null;

        try {
            $Items->saveOrFail($item);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $item,
            $caught->getEntity()
        );

        $this->assertSame(
            'Failed to save entity for model `Items`.',
            $caught->getMessage()
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );

        $this->assertNull(
            $item->id
        );

        $this->assertTrue(
            $item->isNew()
        );

        $this->assertFalse(
            $this->db->inTransaction()
        );
    }

    public function testUpdate(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $Items->patchEntity($item, [
            'name' => 'Test 2',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertFalse(
            $item->isDirty()
        );

        $item = $Items->get(1);

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertArraysAreIdentical(
            [
                'id' => 1,
                'name' => 'Test 2',
            ],
            $item->toArray()
        );
    }

    public function testUpdateChangedPrimaryKey(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $items[0]->set('id', $items[1]->id);
        $items[0]->set('name', 'Updated');

        $caught = null;

        try {
            $Items->save($items[0]);
        } catch (OrmException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            OrmException::class,
            $caught
        );
        $this->assertSame(
            'Primary key values for model `Items` must not be changed.',
            $caught->getMessage()
        );
        $this->assertArraysAreIdentical(
            ['Test 1', 'Test 2'],
            $Items->find(orderBy: ['id' => 'ASC'])
                ->all()
                ->map(static fn(Entity $item): string => $item->name)
                ->toArray()
        );
        $this->assertSame(
            0,
            $this->db->getSavePointLevel()
        );
    }

    public function testUpdateChangedPrimaryKeyInCallback(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `Items` must not be changed.');

        $Items = $this->modelRegistry->use('Items');
        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item->set('name', 'Updated');

        $Items->getEventManager()->on('ORM.beforeSave', static function(Event $event, Entity $entity): void {
            $entity->set('id', 10);
        });

        $Items->save($item);
    }

    public function testUpdateIncompleteCompositePrimaryKey(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Primary key values for model `CompositeItems` must not be null or missing.');

        $CompositeItems = $this->modelRegistry->use('CompositeItems');
        $item = $CompositeItems->newEntity([
            'tenant_id' => 1,
            'name' => 'Updated',
        ], validate: false, new: false);

        $CompositeItems->save($item);
    }

    public function testUpdateMany(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $items = $Items->newEntities([
            [
                'name' => 'Test 1',
            ],
            [
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $this->assertFalse(
            $items[0]->isDirty()
        );

        $this->assertFalse(
            $items[1]->isDirty()
        );

        $Items->patchEntities($items, [
            [
                'name' => 'Test 3',
            ],
            [
                'name' => 'Test 4',
            ],
        ]);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $items = $Items->find()->toArray();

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
            array_map(
                static fn(Item $item): array => $item->toArray(),
                $items,
            )
        );
    }

    public function testUpdateManyBatch(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $data = [];

        for ($i = 0; $i < 1000; $i++) {
            $data[] = [
                'name' => 'Test',
            ];
        }

        $items = $Items->newEntities($data);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $data = [];

        foreach ($items as $i => $item) {
            $data[] = [
                'name' => 'Test '.($i + 1),
            ];
        }

        $Items->patchEntities($items, $data);

        $this->assertTrue(
            $Items->saveMany($items)
        );

        $items = $Items->find()->toArray();

        $this->assertArraysAreIdentical(
            array_map(
                static fn(int $i): string => 'Test '.$i,
                range(1, 1000)
            ),
            array_map(
                static fn(Item $item): string => $item->name,
                $items
            )
        );
    }

    public function testUpdateManyChangedCompositePrimaryKey(): void
    {
        $CompositeItems = $this->modelRegistry->use('CompositeItems');
        $items = $CompositeItems->newEntities([
            [
                'tenant_id' => 1,
                'id' => 1,
                'name' => 'Test 1',
            ],
            [
                'tenant_id' => 2,
                'id' => 1,
                'name' => 'Test 2',
            ],
        ]);

        $this->assertTrue(
            $CompositeItems->saveMany($items)
        );

        $items[0]->set('name', 'Updated 1');
        $items[1]->set('tenant_id', 1);
        $items[1]->set('name', 'Updated 2');

        $caught = null;

        try {
            $CompositeItems->saveMany($items);
        } catch (OrmException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            OrmException::class,
            $caught
        );
        $this->assertArraysAreIdentical(
            ['Test 1', 'Test 2'],
            $CompositeItems->find(orderBy: ['tenant_id' => 'ASC'])
                ->all()
                ->map(static fn(Entity $item): string => $item->get('name'))
                ->toArray()
        );
        $this->assertSame(
            0,
            $this->db->getSavePointLevel()
        );
    }
}
