<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\StaticMacroTrait;
use Fyre\DB\ConnectionManager;
use Fyre\Event\Event;
use Fyre\Form\Validator;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Exceptions\PersistenceFailedException;
use Fyre\ORM\Model;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\RuleSet;
use Tests\Mock\Entities\Post;

use function array_map;
use function class_uses;
use function range;
use function str_contains;
use function str_starts_with;

trait RulesTestTrait
{
    public function testBatchRuleQueries(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $users = range(1, 100)
            |> array_map(static fn(int $id): array => ['id' => $id], ?);

        $Users->insertQuery()
            ->values($users)
            ->execute();

        $posts = range(0, 999)
            |> array_map(static fn(int $i): array => [
                'user_id' => $i % 100 + 1,
                'title' => 'Post '.$i,
            ], ?)
            |> $Posts->newEntities(...);

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'))
            ->add(RuleSet::isUnique(['title']));

        $queries = [
            'references' => 0,
            'unique' => 0,
            'inserts' => 0,
        ];

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$queries): void {
            if (str_contains($sql, 'Users__id')) {
                $queries['references']++;
            } else if (str_contains($sql, 'Posts__title')) {
                $queries['unique']++;
            } else if (str_starts_with($sql, 'INSERT')) {
                $queries['inserts']++;
            }
        });

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 250)
        );

        $this->assertSame(
            4,
            $queries['references']
        );

        $this->assertSame(
            4,
            $queries['unique']
        );

        $this->assertSame(
            1000,
            $queries['inserts']
        );
    }

    public function testBatchRulesRunOncePerEntity(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $checks = 0;
        $saves = 0;

        $Posts->getRules()
            ->add(RuleSet::isUnique(['title']))
            ->add(static function() use (&$checks): bool {
                $checks++;

                return true;
            });

        $Posts->getEventManager()->on('ORM.afterSave', static function() use (&$saves): void {
            $saves++;
        });

        $posts = $Posts->newEntities([
            ['title' => 'First'],
            ['title' => 'Second'],
        ]);

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertSame(
            2,
            $checks
        );

        $this->assertSame(
            2,
            $saves
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(RuleSet::class)
        );
    }

    public function testExistsIn(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testExistsInBatchBindingKey(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $Orders->insertQuery()
            ->values([['tenant_id' => 1, 'id' => 42]])
            ->execute();

        $OrderItems->Orders
            ->setForeignKey(['order_id', 'tenant_id'])
            ->setBindingKey(['id', 'tenant_id']);

        $OrderItems->getRules()
            ->add(RuleSet::existsIn(['order_id', 'tenant_id'], 'Orders'));

        $items = $OrderItems->newEntities([
            ['order_id' => 42, 'tenant_id' => 1],
            ['order_id' => 1, 'tenant_id' => 42],
        ]);

        $this->assertFalse(
            $OrderItems->saveMany($items, batchSize: 2)
        );

        $this->assertEmpty(
            $items[0]->getErrors()
        );

        $this->assertNotEmpty(
            $items[1]->getError('order_id')
        );
    }

    public function testExistsInBatchCallback(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([['id' => 1], ['id' => 2]])
            ->execute();

        $calls = 0;

        $Posts->getRules()->add(RuleSet::existsIn(
            ['user_id'],
            'Users',
            callback: static function(SelectQuery $query) use (&$calls): SelectQuery {
                $calls++;

                return $query->where(['id !=' => 2]);
            }
        ));

        $posts = $Posts->newEntities([
            ['user_id' => 1, 'title' => 'First'],
            ['user_id' => 2, 'title' => 'Second'],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertSame(
            2,
            $calls
        );

        $this->assertEmpty(
            $posts[0]->getErrors()
        );

        $this->assertNotEmpty(
            $posts[1]->getError('user_id')
        );
    }

    public function testExistsInBatchChangedReference(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([['id' => 1]])
            ->execute();

        $Posts->getEventManager()->on('ORM.beforeRules', static function(Event $event, Post $entity): void {
            $entity->set('user_id', 2);
        });

        $Posts->getRules()
            ->add(static function(Post $entity): bool {
                if ($entity->user_id === 2) {
                    $entity->set('user_id', 1);
                }

                return true;
            })
            ->add(RuleSet::existsIn(['user_id'], 'Users'));

        $posts = $Posts->newEntities([
            ['user_id' => 3, 'title' => 'First'],
            ['user_id' => 4, 'title' => 'Second'],
        ]);

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertSame(
            2,
            $Posts->find(conditions: ['user_id' => 1])->count()
        );
    }

    public function testExistsInBatchComposite(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $Orders->insertQuery()
            ->values([
                ['tenant_id' => 1, 'id' => 42],
                ['tenant_id' => 2, 'id' => 43],
            ])
            ->execute();

        $OrderItems->getRules()
            ->add(RuleSet::existsIn(['tenant_id', 'order_id'], 'Orders'));

        $items = $OrderItems->newEntities([
            ['tenant_id' => 1, 'order_id' => 42],
            ['tenant_id' => 2, 'order_id' => 42],
            ['tenant_id' => 2, 'order_id' => 43],
        ]);

        $this->assertFalse(
            $OrderItems->saveMany($items, batchSize: 3)
        );

        $this->assertEmpty(
            $items[0]->getErrors()
        );

        $this->assertNotEmpty(
            $items[1]->getError('tenant_id')
        );

        $this->assertNotEmpty(
            $items[1]->getError('order_id')
        );

        $this->assertEmpty(
            $items[2]->getErrors()
        );
    }

    public function testExistsInBatchFailure(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users', message: 'Unknown user.'))
            ->add(static function(Post $entity): bool {
                if ($entity->title === 'Invalid') {
                    $entity->setError('title', 'Invalid title.');

                    return false;
                }

                return true;
            });

        $posts = $Posts->newEntities([
            ['user_id' => null, 'title' => 'First'],
            ['user_id' => null, 'title' => 'Second'],
            ['user_id' => 42, 'title' => 'Invalid'],
            ['user_id' => 42, 'title' => 'Fourth'],
        ]);

        $caught = null;

        try {
            $Posts->saveManyOrFail($posts, batchSize: 2);
        } catch (PersistenceFailedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(
            PersistenceFailedException::class,
            $caught
        );

        $this->assertSame(
            $posts[2],
            $caught->getEntity()
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => ['Unknown user.'],
                'title' => ['Invalid title.'],
            ],
            $posts[2]->getErrors()
        );

        $this->assertSame(
            0,
            $Posts->find()->count()
        );

        $this->assertNull(
            $posts[0]->id
        );

        $this->assertTrue(
            $posts[0]->isNew()
        );

        $this->assertTrue(
            $posts[0]->isDirty()
        );
    }

    public function testExistsInBatchParameterLimit(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'));

        $posts = range(1, 501)
            |> array_map(static fn(int $id): array => [
                'user_id' => $id,
                'title' => 'Test',
            ], ?)
            |> $Posts->newEntities(...);

        $lookups = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$lookups): void {
            if (str_contains($sql, 'Users__id')) {
                $lookups++;
            }
        });

        $this->assertFalse(
            $Posts->saveMany($posts, events: false, batchSize: 501)
        );

        $this->assertSame(
            2,
            $lookups
        );

        $this->assertNotEmpty(
            $posts[0]->getError('user_id')
        );

        $this->assertNotEmpty(
            $posts[500]->getError('user_id')
        );
    }

    public function testExistsInBatchStringComparison(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([
                ['name' => 'Alice'],
                ['name' => "O'Brien"],
            ])
            ->execute();

        $Posts->getRules()
            ->add(RuleSet::existsIn(['title'], 'Users', targetFields: ['name']));

        $posts = $Posts->newEntities([
            ['title' => 'ALICE'],
            ['title' => "O'Brien"],
            ['title' => 'Missing'],
        ]);

        $matches = $Users->exists(['name' => 'ALICE']);
        $lookups = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$lookups): void {
            if (str_contains($sql, 'Users__name')) {
                $lookups++;
            }
        });

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 3)
        );

        $this->assertSame(
            1,
            $lookups
        );

        $this->assertSame(
            !$matches,
            $posts[0]->hasErrors()
        );

        $this->assertEmpty(
            $posts[1]->getErrors()
        );

        $this->assertNotEmpty(
            $posts[2]->getError('title')
        );
    }

    public function testExistsInBatchUnchangedReference(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'));

        $posts = $Posts->newEntities([
            ['user_id' => 10, 'title' => 'First'],
            ['user_id' => 20, 'title' => 'Second'],
        ]);

        $Posts->saveManyOrFail($posts, checkRules: false, batchSize: 2);

        $posts[0]->set('title', 'Updated');
        $posts[1]->set('user_id', null);

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertTrue(
            $Posts->exists(['title' => 'Updated', 'user_id' => 10])
        );

        $this->assertTrue(
            $Posts->exists(['title' => 'Second', 'user_id IS' => null])
        );
    }

    public function testExistsInBatchWithUniqueRule(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['user_id'], 'Users'))
            ->add(RuleSet::isUnique(['title']));

        $posts = $Posts->newEntities([
            ['user_id' => null, 'title' => 'Duplicate'],
            ['user_id' => 42, 'title' => 'Duplicate'],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertEmpty(
            $posts[0]->getErrors()
        );

        $this->assertNotEmpty(
            $posts[1]->getError('title')
        );

        $this->assertNotEmpty(
            $posts[1]->getError('user_id')
        );

        $this->assertSame(
            0,
            $Posts->find()->count()
        );
    }

    public function testExistsInBindingKey(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([['name' => 'Alice']])
            ->execute();

        $Posts->Users
            ->setForeignKey('title')
            ->setBindingKey('name');

        $Posts->getRules()
            ->add(RuleSet::existsIn(['title'], 'Users'));

        $post = $Posts->newEntity(['title' => 'Alice']);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testExistsInCallback(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(
            ['user_id'],
            'Users',
            callback: static fn(SelectQuery $q): SelectQuery => $q->where(['id !=' => 1])
        ));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );
    }

    public function testExistsInInvalid(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => [
                    'The user_id must exist in the Users table.',
                ],
            ],
            $post->getErrors()
        );
    }

    public function testExistsInMissingRelationship(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Model `Posts` does not have a relationship to `Missing`.');

        $Posts = $this->modelRegistry->use('Posts');
        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);
        $rules->add(RuleSet::existsIn(['user_id'], 'Missing'));

        $post = $Posts->newEntity([
            'user_id' => 1,
        ], validate: false);

        $rules->validate($post);
    }

    public function testExistsInMorphDetached(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->getRules()
            ->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $note = $Notes->newEntity([
            'subject_type' => null,
            'subject_id' => null,
        ]);

        $this->assertTrue(
            $Notes->save($note, saveRelated: false)
        );
    }

    public function testExistsInMorphIncompleteReference(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->getRules()
            ->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $note = $Notes->newEntity(['subject_type' => 'post']);

        $this->assertFalse(
            $Notes->save($note, saveRelated: false)
        );

        $this->assertNotEmpty(
            $note->getError('subject_id')
        );
    }

    public function testExistsInMorphTypeChange(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Notes]);
        $rules->add(RuleSet::existsIn(['subject_id'], 'Subject'));

        $Notes->setRules($rules);

        $Items->insertQuery()
            ->values([['id' => 42]])
            ->execute();

        $note = $Notes->newEntity([
            'subject_type' => 'item',
            'subject_id' => 42,
        ]);

        $this->assertTrue(
            $Notes->save($note)
        );

        $note->set('subject_type', 'post');

        $this->assertFalse(
            $Notes->save($note)
        );

        $this->assertNotEmpty(
            $note->getError('subject_id')
        );
    }

    public function testExistsInNull(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users', allowNullableNulls: false));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => null,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertFalse(
            $Posts->save($post)
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => [
                    'The user_id must exist in the Users table.',
                ],
            ],
            $post->getErrors()
        );
    }

    public function testExistsInNullNullable(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['user_id'], 'Users'));

        $Posts->setRules($rules);

        $post = $Posts->newEntity([
            'user_id' => null,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testExistsInTargetFields(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $rules = $this->container->build(RuleSet::class, ['model' => $Posts]);

        $rules->add(RuleSet::existsIn(['title'], 'Users', targetFields: ['name']));

        $Posts->setRules($rules);

        $user = $Users->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Users->save($user)
        );

        $post = $Posts->newEntity([
            'user_id' => 1,
            'title' => 'Test',
            'content' => 'This is the content.',
        ]);

        $this->assertTrue(
            $Posts->save($post)
        );
    }

    public function testIsClean(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isClean(['name']));

        $Items->setRules($rules);

        $item = $Items->newEntity([
            'name' => 'Test 1',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item->name = 'Test 2';

        $this->assertFalse(
            $Items->save($item)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name cannot be modified.',
                ],
            ],
            $item->getErrors()
        );
    }

    public function testIsUnique(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $item2 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertFalse(
            $Items->save($item2)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $item2->getErrors()
        );
    }

    public function testIsUniqueBatchAcrossBatches(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->getRules()
            ->add(RuleSet::isUnique(['name']));

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
            ['name' => 'Third'],
            ['name' => 'First'],
        ]);

        $this->assertFalse(
            $Items->saveMany($items, batchSize: 2)
        );

        $this->assertEmpty(
            $items[0]->getErrors()
        );

        $this->assertNotEmpty(
            $items[3]->getError('name')
        );

        $this->assertNull(
            $items[0]->id
        );

        $this->assertSame(
            0,
            $Items->find()->count()
        );
    }

    public function testIsUniqueBatchBeforeRules(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::isUnique(['title']));

        $posts = $Posts->newEntities([
            ['title' => 'First'],
            ['title' => 'Second'],
        ]);

        $Posts->saveManyOrFail($posts);

        $posts[0]->set('content', 'Edited');
        $posts[1]->set('content', 'Edited');

        $Posts->getEventManager()->on('ORM.beforeRules', static function(Event $event, Post $entity): void {
            $entity->set('title', 'Duplicate');
        });

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertNotEmpty(
            $posts[1]->getError('title')
        );
    }

    public function testIsUniqueBatchCallback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->getRules()->add(RuleSet::isUnique(
            ['name'],
            callback: static fn(SelectQuery $query): SelectQuery => $query->where(['name !=' => 'Ignored'])
        ));

        $items = $Items->newEntities([
            ['name' => 'Ignored'],
            ['name' => 'Ignored'],
            ['name' => 'Duplicate'],
            ['name' => 'Duplicate'],
        ]);

        $this->assertFalse(
            $Items->saveMany($items, batchSize: 4)
        );

        $this->assertEmpty(
            $items[1]->getErrors()
        );

        $this->assertNotEmpty(
            $items[3]->getError('name')
        );
    }

    public function testIsUniqueBatchComposite(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::isUnique(['user_id', 'title'], message: 'Duplicate post.'));

        $posts = $Posts->newEntities([
            ['user_id' => 1, 'title' => 'Test'],
            ['user_id' => 2, 'title' => 'Test'],
            ['user_id' => 1, 'title' => 'Test'],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 3)
        );

        $this->assertEmpty(
            $posts[0]->getErrors()
        );

        $this->assertEmpty(
            $posts[1]->getErrors()
        );

        $this->assertArraysAreIdentical(
            [
                'user_id' => ['Duplicate post.'],
                'title' => ['Duplicate post.'],
            ],
            $posts[2]->getErrors()
        );
    }

    public function testIsUniqueBatchDatabaseComparison(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([['name' => 'Stored']])
            ->execute();

        $Items->getRules()
            ->add(RuleSet::isUnique(['name']));

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'FIRST'],
            ['name' => 'STORED'],
            ['name' => 'Stored'],
        ]);

        $matches = $Items->exists(['name' => 'STORED']);

        $this->assertFalse(
            $Items->saveMany($items, batchSize: 4)
        );

        $this->assertEmpty(
            $items[0]->getErrors()
        );

        $this->assertSame(
            $matches,
            $items[1]->hasErrors()
        );

        $this->assertSame(
            $matches,
            $items[2]->hasErrors()
        );

        $this->assertNotEmpty(
            $items[3]->getError('name')
        );
    }

    public function testIsUniqueBatchKeyLimit(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->getRules()
            ->add(RuleSet::isUnique(['name']));

        $items = range(1, 499)
            |> array_map(static fn(int $id): array => ['name' => 'Item '.$id], ?)
            |> $Items->newEntities(...);

        $items[] = $Items->newEntity(['name' => 'Item 1']);

        $lookups = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$lookups): void {
            if (str_contains($sql, 'Items__name')) {
                $lookups++;
            }
        });

        $this->assertFalse(
            $Items->saveMany($items, batchSize: 500)
        );

        $this->assertSame(1, $lookups);

        $this->assertEmpty(
            $items[0]->getErrors()
        );

        $this->assertNotEmpty(
            $items[499]->getError('name')
        );
    }

    public function testIsUniqueBatchMissingField(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->getRules()
            ->add(RuleSet::isUnique(['tenant_id']));

        $notes = $Notes->newEntities([
            ['tenant_id' => 2],
            ['tenant_id' => 3],
            ['name' => 'Default tenant'],
            ['tenant_id' => 1],
        ]);

        $lookups = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$lookups): void {
            if (str_contains($sql, 'Notes__tenant_id')) {
                $lookups++;
            }
        });

        $this->assertFalse(
            $Notes->saveMany($notes, batchSize: 2)
        );

        $this->assertSame(
            3,
            $lookups
        );

        $this->assertNotEmpty(
            $notes[3]->getError('tenant_id')
        );

        $this->assertSame(
            0,
            $Notes->find()->count()
        );
    }

    public function testIsUniqueBatchNull(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::isUnique(['user_id']))
            ->add(RuleSet::isUnique(['content'], allowMultipleNulls: false));

        $posts = $Posts->newEntities([
            ['title' => 'First', 'user_id' => null, 'content' => null],
            ['title' => 'Second', 'user_id' => null, 'content' => null],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertEmpty(
            $posts[0]->getErrors()
        );

        $this->assertEmpty(
            $posts[1]->getError('user_id')
        );

        $this->assertNotEmpty(
            $posts[1]->getError('content')
        );
    }

    public function testIsUniqueBatchSingleCandidate(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([
                ['title' => 'Stored', 'user_id' => 42],
            ])
            ->execute();

        $Posts->getRules()
            ->add(RuleSet::isUnique(['user_id']));

        $posts = $Posts->newEntities([
            ['title' => 'First', 'user_id' => null],
            ['title' => 'Second', 'user_id' => 42],
            ['title' => 'Third', 'user_id' => null],
        ]);

        $this->assertFalse(
            $Posts->saveMany($posts, batchSize: 3)
        );

        $this->assertEmpty(
            $posts[0]->getErrors()
        );

        $this->assertNotEmpty(
            $posts[1]->getError('user_id')
        );

        $this->assertEmpty(
            $posts[2]->getErrors()
        );
    }

    public function testIsUniqueBatchUpdates(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->getRules()
            ->add(RuleSet::isUnique(['name']));

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
        ]);

        $Items->saveManyOrFail($items);

        $items[0]->set('name', 'Changed');
        $items[1]->set('name', 'First');

        $this->assertTrue(
            $Items->saveMany($items, batchSize: 2)
        );
    }

    public function testIsUniqueBatchUsesWriteConnection(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $reader = $this->container->use(ConnectionManager::class)->build($this->db->getConfig());
        $Items->setConnection($reader, Model::READ);

        $Items->getRules()
            ->add(RuleSet::isUnique(['name']));

        $items = $Items->newEntities([
            ['name' => 'First'],
            ['name' => 'Second'],
            ['name' => 'First'],
        ]);

        try {

            $this->assertFalse(
                $Items->saveMany($items, batchSize: 2)
            );

            $this->assertNotEmpty(
                $items[2]->getError('name')
            );

            $this->assertNull(
                $items[0]->id
            );
        } finally {
            $reader->disconnect();
        }
    }

    public function testIsUniqueCallback(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(
            ['name'],
            callback: static fn(SelectQuery $q): SelectQuery => $q->where(['name !=' => 'Test'])
        ));

        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $item2 = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertTrue(
            $Items->save($item2)
        );
    }

    public function testIsUniqueNull(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name'], allowMultipleNulls: false));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => null,
        ]);

        $item2 = $Items->newEntity([
            'name' => null,
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertFalse(
            $Items->save($item2)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $item2->getErrors()
        );
    }

    public function testIsUniqueNullMultiple(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $item1 = $Items->newEntity([
            'name' => null,
        ]);

        $item2 = $Items->newEntity([
            'name' => null,
        ]);

        $this->assertTrue(
            $Items->save($item1)
        );

        $this->assertTrue(
            $Items->save($item2)
        );
    }

    public function testIsUniqueSaveMany(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $items = $Items->newEntities([
            [
                'name' => 'Test',
            ],
            [
                'name' => 'Test',
            ],
        ]);

        $this->assertFalse(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $items[1]->getErrors()
        );
    }

    public function testIsUniqueSaveManyNull(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $validator = $this->container->build(Validator::class);
        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name'], allowMultipleNulls: false));

        $Items->setValidator($validator);
        $Items->setRules($rules);

        $items = $Items->newEntities([
            [
                'name' => null,
            ],
            [
                'name' => null,
            ],
        ]);

        $this->assertFalse(
            $Items->saveMany($items)
        );

        $this->assertArraysAreIdentical(
            [
                'name' => [
                    'The name must be unique.',
                ],
            ],
            $items[1]->getErrors()
        );
    }

    public function testIsUniqueUnchanged(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->getRules()
            ->add(RuleSet::isUnique(['user_id', 'title']));

        $posts = $Posts->newEntities([
            ['user_id' => 1, 'title' => 'First'],
            ['user_id' => 2, 'title' => 'First'],
        ]);

        $Posts->saveManyOrFail($posts);

        $queries = [];

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$queries): void {
            if (str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'SELECT')) {
                $queries[] = $sql;
            }
        });

        $posts[0]->set('content', 'First edit');

        $this->assertTrue(
            $Posts->save($posts[0])
        );

        $posts[0]->set('content', 'Edited again');
        $posts[1]->set('content', 'Second edit');

        $this->assertTrue(
            $Posts->saveMany($posts, batchSize: 2)
        );

        $this->assertCount(
            2,
            $queries
        );

        $this->assertStringStartsWith(
            'UPDATE',
            $queries[0]
        );

        $this->assertStringStartsWith(
            'UPDATE',
            $queries[1]
        );

        $posts[1]->set('user_id', 1);

        $this->assertFalse(
            $Posts->save($posts[1])
        );

        $this->assertNotEmpty(
            $posts[1]->getError('title')
        );
    }

    public function testIsUniqueUnchangedCallback(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $posts = $Posts->newEntities([
            ['title' => 'Same'],
            ['title' => 'Same'],
        ]);

        $Posts->saveManyOrFail($posts);

        $Posts->getRules()->add(RuleSet::isUnique(
            ['title'],
            callback: static fn(SelectQuery $query): SelectQuery => $query->where(['title !=' => 'Ignored'])
        ));

        $posts[0]->set('content', 'Edited');

        $this->assertFalse(
            $Posts->save($posts[0])
        );

        $this->assertNotEmpty(
            $posts[0]->getError('title')
        );
    }

    public function testIsUniqueUpdate(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $rules = $this->container->build(RuleSet::class, ['model' => $Items]);

        $rules->add(RuleSet::isUnique(['name']));

        $Items->setRules($rules);

        $item = $Items->newEntity([
            'name' => 'Test',
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $item->setDirty('name', true);

        $this->assertTrue(
            $Items->save($item)
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            StaticMacroTrait::class,
            class_uses(RuleSet::class)
        );
    }
}
