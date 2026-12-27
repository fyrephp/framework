<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fyre\Core\Traits\MacroTrait;
use Fyre\ORM\EntityLocator;
use Fyre\ORM\Result;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Mock\Entities\Item;
use Tests\Mock\Enums\State;
use Tests\Mock\Enums\Status;
use WeakReference;

use function class_uses;
use function json_encode;

trait ResultTestTrait
{
    /**
     * @return array<string, array{class-string<State>|class-string<Status>, string|null}>
     */
    public static function resultHydratesInvalidEnumAsNullProvider(): array
    {
        return [
            'enum null' => [Status::class, null],
            'invalid enum as null' => [Status::class, 'invalid'],
            'invalid unit enum as null' => [State::class, 'Invalid'],
        ];
    }

    public function testCollection(): void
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

        $items = $Items->find()
            ->getResult();

        $this->assertArraysAreIdentical(
            [
                1 => 'Test 1',
                2 => 'Test 2',
            ],
            $items->combine('id', 'name')->toArray()
        );
    }

    public function testColumnCount(): void
    {
        $this->assertSame(
            2,
            $this->modelRegistry->use('Items')
                ->find()
                ->getResult()
                ->columnCount()
        );
    }

    public function testColumns(): void
    {
        $this->assertArraysAreIdentical(
            [
                'Items__id',
                'Items__name',
            ],
            $this->modelRegistry->use('Items')
                ->find()
                ->getResult()
                ->columns()
        );
    }

    public function testFetch(): void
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

        $item = $Items->find()
            ->getResult()
            ->fetch(1);

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            'Items',
            $item->getModelAlias()
        );

        $this->assertSame(
            2,
            $item->id
        );
    }

    public function testFetchDuringIteration(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3]])
            ->execute();

        $posts = $Posts->find(orderBy: 'Posts.id')->all();
        $iterator = $posts->getIterator();
        $first = $iterator->current();

        $last = $posts->fetch(2);

        $this->assertSame(
            3,
            $last?->id
        );

        $this->assertSame(
            $first,
            $posts->fetch(0)
        );

        $iterator->next();

        $this->assertSame(
            $posts->fetch(1),
            $iterator->current()
        );

        $this->assertSame(
            [$first, $iterator->current(), $last],
            $posts->toArray()
        );

        $this->assertNull(
            $posts->fetch(3)
        );
    }

    public function testFetchWithoutBuffering(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3]])
            ->execute();

        $posts = $Posts->find(orderBy: 'Posts.id')
            ->disableBuffering()
            ->all();

        $this->assertSame(
            1,
            $posts->fetch(0)?->id
        );

        $this->assertSame(
            3,
            $posts->fetch(1)?->id
        );

        $this->assertNull(
            $posts->fetch(0)
        );
    }

    public function testFirst(): void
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

        $item = $Items->find()
            ->getResult()
            ->first();

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            'Items',
            $item->getModelAlias()
        );

        $this->assertSame(
            1,
            $item->id
        );
    }

    public function testFree(): void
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

        $result = $Items->find()->getResult();
        $result->free();

        $this->assertArraysAreIdentical(
            [],
            $result->toArray()
        );
    }

    public function testFreeAfterFetch(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]])
            ->execute();

        $posts = $Posts->find(orderBy: 'Posts.id')->all();
        $first = $posts->fetch(0);

        $posts->free();

        $this->assertSame(
            [$first],
            $posts->toArray()
        );

        $this->assertNull(
            $posts->fetch(1)
        );
    }

    public function testJson(): void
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

        $items = $Items->find()
            ->getResult();

        $this->assertSame(
            '[{"id":1,"name":"Test 1"},{"id":2,"name":"Test 2"}]',
            json_encode($items)
        );
    }

    public function testLast(): void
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

        $item = $Items->find()
            ->getResult()
            ->last();

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            'Items',
            $item->getModelAlias()
        );

        $this->assertSame(
            2,
            $item->id
        );
    }

    public function testMacro(): void
    {
        $this->assertContains(
            MacroTrait::class,
            class_uses(Result::class)
        );
    }

    public function testResult(): void
    {
        $this->assertInstanceOf(
            Result::class,
            $this->modelRegistry->use('Items')->find()->getResult()
        );
    }

    public function testResultChunkedContain(): void
    {
        $Posts = $this->modelRegistry->use('Posts');
        $Comments = $this->modelRegistry->use('Comments');

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3]])
            ->execute();

        $Comments->insertQuery()
            ->values([['post_id' => 1], ['post_id' => 3]])
            ->execute();

        $lookups = 0;

        $Comments->getEventManager()->on('ORM.beforeFind', static function() use (&$lookups): void {
            $lookups++;
        });

        $posts = $Posts->find(contain: 'Comments', orderBy: 'Posts.id')
            ->disableBuffering(chunkSize: 2)
            ->all();

        $this->assertSame(
            0,
            $lookups
        );

        $first = $posts->first();

        $this->assertNotNull(
            $first
        );

        $this->assertSame(
            1,
            $first->id
        );

        $this->assertSame(
            1,
            $first->comments[0]->post_id
        );

        $this->assertSame(
            1,
            $lookups
        );

        $comment = WeakReference::create($first->comments[0]);
        unset($first);

        $second = $posts->first();

        $this->assertNotNull(
            $second
        );

        $this->assertSame(
            2,
            $second->id
        );

        $this->assertSame(
            [],
            $second->comments
        );

        $this->assertSame(
            1,
            $lookups
        );

        $this->assertNull(
            $comment->get()
        );

        $remaining = $posts->toArray();

        $this->assertCount(
            1,
            $remaining
        );

        $this->assertSame(
            3,
            $remaining[0]->comments[0]->post_id
        );

        $this->assertSame(
            2,
            $lookups
        );

        $this->assertSame(
            [],
            $posts->toArray()
        );
    }

    public function testResultChunkedContainFree(): void
    {
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3]])
            ->execute();

        $posts = $Posts->find(contain: 'Comments', orderBy: 'Posts.id')
            ->disableBuffering(chunkSize: 2)
            ->all();

        $this->assertSame(
            1,
            $posts->first()?->id
        );

        $posts->free();

        $this->assertSame(
            [],
            $posts->toArray()
        );
    }

    public function testResultChunkedContainGroupLimit(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');
        $Comments = $this->modelRegistry->use('Comments');

        $Users->insertQuery()
            ->values([['id' => 1, 'name' => 'Alice']])
            ->execute();

        $Posts->insertQuery()
            ->values([['id' => 1], ['id' => 2], ['id' => 3]])
            ->execute();

        $Comments->insertQuery()
            ->values([
                ['id' => 1, 'post_id' => 1, 'user_id' => 1],
                ['id' => 2, 'post_id' => 1, 'user_id' => 1],
                ['id' => 3, 'post_id' => 2, 'user_id' => 1],
                ['id' => 4, 'post_id' => 3, 'user_id' => 1],
                ['id' => 5, 'post_id' => 3, 'user_id' => 1],
            ])
            ->execute();

        $posts = $Posts->find(contain: [
            'Comments' => [
                'contain' => 'Users',
                'orderBy' => ['Comments.id' => 'DESC'],
                'limit' => 1,
            ],
        ])
            ->orderBy('Posts.id')
            ->disableBuffering(chunkSize: 2)
            ->toArray();

        $this->assertCount(
            1,
            $posts[0]->comments
        );

        $this->assertSame(
            2,
            $posts[0]->comments[0]->id
        );

        $this->assertSame(
            3,
            $posts[1]->comments[0]->id
        );

        $this->assertCount(
            1,
            $posts[2]->comments
        );

        $this->assertSame(
            5,
            $posts[2]->comments[0]->id
        );

        $this->assertSame(
            'Alice',
            $posts[2]->comments[0]->user->name
        );
    }

    public function testResultHydratesComputedFields(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([['id' => 1, 'name' => 'Alice']])
            ->execute();

        $Posts->insertQuery()
            ->values([
                ['user_id' => 1, 'title' => 'First'],
                ['user_id' => 1, 'title' => 'Second'],
            ])
            ->execute();

        $query = $Posts->find(contain: 'Users', orderBy: 'Posts.id');

        $posts = $query
            ->select([
                'Posts__label' => $query->func()->upper('Posts.title'),
                'Users__label' => 'Users.name',
                'extra__title' => 'Posts.title',
            ])
            ->toArray();

        $this->assertSame(
            'FIRST',
            $posts[0]->get('label')
        );

        $this->assertSame(
            'SECOND',
            $posts[1]->get('label')
        );

        $this->assertSame(
            'Alice',
            $posts[1]->user->get('label')
        );

        $this->assertSame(
            'Second',
            $posts[1]->get('extra__title')
        );
    }

    public function testResultHydratesDefaultEntity(): void
    {
        $Products = $this->modelRegistry->use('Products', 'CompositeItems');

        $Products->insertQuery()
            ->values([['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard']])
            ->execute();

        $product = $Products->get([1, 7]);

        $this->assertNotNull(
            $product
        );

        $this->assertSame(
            'Products',
            $product->getModelAlias()
        );

        $this->assertFalse(
            $product->isNew()
        );

        $this->assertFalse(
            $product->isDirty()
        );

        $this->assertArraysAreIdentical(
            ['tenant_id', 'id', 'name'],
            $product->getOriginalFields()
        );

        $this->assertSame(
            '{"tenant_id":1,"id":7,"name":"Keyboard"}',
            json_encode($product)
        );

        $product->set('name', 'Mouse');

        $this->assertTrue(
            $product->isDirty('name')
        );

        $this->assertSame(
            'Keyboard',
            $product->getOriginal('name')
        );

        $this->assertTrue(
            $Products->save($product)
        );

        $this->assertSame(
            'Mouse',
            $Products->get([1, 7])?->get('name')
        );
    }

    public function testResultHydratesEnum(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', Status::class);

        $Items->insertQuery()
            ->values([
                ['name' => 'draft'],
                ['name' => 'published'],
                ['name' => null],
            ])
            ->execute();

        $items = $Items->find(orderBy: 'Items.id')
            ->disableBuffering()
            ->toArray();

        $this->assertInstanceOf(
            Item::class,
            $items[0]
        );

        $this->assertSame(
            Status::Draft,
            $items[0]->name
        );

        $this->assertSame(
            Status::Published,
            $items[1]->name
        );

        $this->assertNull(
            $items[2]->name
        );
    }

    /**
     * @param class-string<State>|class-string<Status> $enumClass
     */
    #[DataProvider('resultHydratesInvalidEnumAsNullProvider')]
    public function testResultHydratesInvalidEnumAsNull(string $enumClass, string|null $value): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', $enumClass);

        $Items->insertQuery()
            ->values([['name' => $value]])
            ->execute();

        $item = $Items->find()
            ->getResult()
            ->first();

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertNull(
            $item->name
        );
    }

    public function testResultHydratesJoinedAndMatchingEntities(): void
    {
        $Parents = $this->modelRegistry->use('CascadeParents');
        $Children = $this->modelRegistry->use('CascadeChildren');

        $Children->belongsTo('CascadeParents');

        $Parents->insertQuery()
            ->values([['id' => 1]])
            ->execute();

        $Children->insertQuery()
            ->values([['id' => 2, 'cascade_parent_id' => 1]])
            ->execute();

        $child = $Children->get(2, contain: 'CascadeParents');

        $this->assertNotNull(
            $child
        );

        $parent = $child->get('cascade_parent');

        $this->assertSame(
            'CascadeParents',
            $parent->getModelAlias()
        );

        $this->assertSame(
            1,
            $parent->get('id')
        );

        $this->assertFalse(
            $parent->isNew()
        );

        $this->assertFalse(
            $parent->isDirty()
        );

        $child = $Children->find()
            ->matching('CascadeParents')
            ->firstOrFail();

        $match = $child->get('_matchingData')['CascadeParents'];

        $this->assertSame(
            2,
            $child->get('id')
        );

        $this->assertSame(
            'CascadeParents',
            $match->getModelAlias()
        );

        $this->assertSame(
            1,
            $match->get('id')
        );

        $this->assertFalse(
            $match->isNew()
        );

        $this->assertFalse(
            $match->isDirty()
        );
    }

    public function testResultHydratesJoinedMatchingAlias(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');

        $Users->insertQuery()
            ->values([
                ['id' => 1, 'name' => 'Alice'],
                ['id' => 2, 'name' => 'Bob'],
            ])
            ->execute();

        $Posts->insertQuery()
            ->values([
                ['user_id' => 2],
                ['user_id' => 1],
            ])
            ->execute();

        $posts = $Posts->find(contain: 'Users', orderBy: 'Posts.id')
            ->matching('Users')
            ->toArray();

        $this->assertSame(
            'Bob',
            $posts[0]->user->name
        );

        $this->assertSame(
            'Bob',
            $posts[0]->get('_matchingData')['Users']->name
        );

        $this->assertSame(
            'Alice',
            $posts[1]->user->name
        );

        $this->assertSame(
            'Alice',
            $posts[1]->get('_matchingData')['Users']->name
        );
    }

    public function testResultHydratesMappedEntity(): void
    {
        $this->container->use(EntityLocator::class)->map('CompositeItems', Item::class);

        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $CompositeItems->insertQuery()
            ->values([['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard']])
            ->execute();

        $item = $CompositeItems->get([1, 7]);

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            'CompositeItems',
            $item->getModelAlias()
        );

        $this->assertSame(
            'Keyboard',
            $item->name
        );

        $this->assertFalse(
            $item->isNew()
        );

        $this->assertFalse(
            $item->isDirty()
        );
    }

    public function testResultHydratesNestedJoins(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Posts = $this->modelRegistry->use('Posts');
        $Comments = $this->modelRegistry->use('Comments');

        $Users->insertQuery()
            ->values([['id' => 1, 'name' => 'Alice']])
            ->execute();

        $Posts->insertQuery()
            ->values([
                ['id' => 2, 'user_id' => 1],
                ['id' => 3, 'user_id' => null],
            ])
            ->execute();

        $Comments->insertQuery()
            ->values([
                ['post_id' => null],
                ['post_id' => 2],
                ['post_id' => 3],
                ['post_id' => null],
            ])
            ->execute();

        $comments = $Comments->find(
            contain: 'Posts.Users',
            orderBy: 'Comments.id'
        )->toArray();

        $this->assertNull(
            $comments[0]->post
        );

        $this->assertSame(
            2,
            $comments[1]->post->id
        );

        $this->assertSame(
            1,
            $comments[1]->post->user->id
        );

        $this->assertSame(
            'Alice',
            $comments[1]->post->user->name
        );

        $this->assertSame(
            3,
            $comments[2]->post->id
        );

        $this->assertNull(
            $comments[2]->post->user
        );

        $this->assertNull(
            $comments[3]->post
        );
    }

    public function testResultHydratesUnitEnum(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', State::class);

        $Items->insertQuery()
            ->values([['name' => 'Draft']])
            ->execute();

        $item = $Items->find()
            ->getResult()
            ->first();

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            State::Draft,
            $item->name
        );
    }
}
