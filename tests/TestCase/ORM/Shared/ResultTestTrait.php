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

use function class_uses;
use function json_encode;

trait ResultTestTrait
{
    /**
     * @return array<string, array{class-string<State>|class-string<Status>, string}>
     */
    public static function resultHydratesInvalidEnumAsNullProvider(): array
    {
        return [
            'enum null' => [Status::class, 'INSERT INTO items (name) VALUES (NULL)'],
            'invalid enum as null' => [Status::class, "INSERT INTO items (name) VALUES ('invalid')"],
            'invalid unit enum as null' => [State::class, "INSERT INTO items (name) VALUES ('Invalid')"],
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

    public function testResultHydratesDefaultEntity(): void
    {
        $Products = $this->modelRegistry->use('Products', 'CompositeItems');

        $Products->insertQuery()
            ->values([['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard']])
            ->execute();

        $product = $Products->get([1, 7]);

        $this->assertSame('Products', $product->getModelAlias());
        $this->assertFalse($product->isNew());
        $this->assertFalse($product->isDirty());

        $this->assertArraysAreIdentical(
            ['tenant_id', 'id', 'name'],
            $product->getOriginalFields()
        );

        $this->assertSame(
            '{"tenant_id":1,"id":7,"name":"Keyboard"}',
            json_encode($product)
        );

        $product->set('name', 'Mouse');

        $this->assertTrue($product->isDirty('name'));
        $this->assertSame('Keyboard', $product->getOriginal('name'));

        $this->assertTrue($Products->save($product));
        $this->assertSame('Mouse', $Products->get([1, 7])->get('name'));
    }

    public function testResultHydratesEnum(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', Status::class);

        $this->db->query("INSERT INTO items (name) VALUES ('draft')");

        $item = $Items->find()
            ->getResult()
            ->first();

        $this->assertInstanceOf(
            Item::class,
            $item
        );

        $this->assertSame(
            Status::Draft,
            $item->name
        );
    }

    /**
     * @param class-string<State>|class-string<Status> $enumClass
     */
    #[DataProvider('resultHydratesInvalidEnumAsNullProvider')]
    public function testResultHydratesInvalidEnumAsNull(string $enumClass, string $sql): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', $enumClass);

        $this->db->query($sql);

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
        $Children = $this->modelRegistry->use('CascadeChildren');
        $Children->belongsTo('CascadeParents');

        $this->db->query('INSERT INTO cascade_parents (id) VALUES (1)');
        $this->db->query('INSERT INTO cascade_children (id, cascade_parent_id) VALUES (2, 1)');

        $child = $Children->get(2, contain: 'CascadeParents');
        $parent = $child->get('cascade_parent');

        $this->assertSame('CascadeParents', $parent->getModelAlias());
        $this->assertSame(1, $parent->get('id'));
        $this->assertFalse($parent->isNew());
        $this->assertFalse($parent->isDirty());

        $child = $Children->find()
            ->matching('CascadeParents')
            ->first();

        $match = $child->get('_matchingData')['CascadeParents'];

        $this->assertSame('CascadeParents', $match->getModelAlias());
        $this->assertSame(1, $match->get('id'));
        $this->assertFalse($match->isNew());
        $this->assertFalse($match->isDirty());
    }

    public function testResultHydratesMappedEntity(): void
    {
        $this->container->use(EntityLocator::class)->map('CompositeItems', Item::class);

        $CompositeItems = $this->modelRegistry->use('CompositeItems');

        $CompositeItems->insertQuery()
            ->values([['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard']])
            ->execute();

        $item = $CompositeItems->get([1, 7]);

        $this->assertInstanceOf(Item::class, $item);
        $this->assertSame('CompositeItems', $item->getModelAlias());
        $this->assertSame('Keyboard', $item->name);
        $this->assertFalse($item->isNew());
        $this->assertFalse($item->isDirty());
    }

    public function testResultHydratesUnitEnum(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Items->getSchema()->setEnumClass('name', State::class);

        $this->db->query("INSERT INTO items (name) VALUES ('Draft')");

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
