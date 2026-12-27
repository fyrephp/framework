<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\ORM\Entity;
use Fyre\ORM\Queries\SelectQuery;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_fill;
use function array_map;
use function range;

trait CompositeRelationshipTestTrait
{
    protected const ORDERS_WITH_ITEMS = [
        ['tenant_id' => 1, 'id' => 42, 'order_items' => [['name' => 'Keyboard']]],
        ['tenant_id' => 2, 'id' => 42, 'order_items' => [['name' => 'Mouse']]],
    ];

    protected const ORDERS_WITH_PRODUCTS = [
        [
            'tenant_id' => 1,
            'id' => 42,
            'products' => [
                ['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard'],
            ],
        ],
        [
            'tenant_id' => 2,
            'id' => 42,
            'products' => [
                ['tenant_id' => 2, 'id' => 7, 'name' => 'Mouse'],
            ],
        ],
    ];

    #[DataProvider('singleStrategyProvider')]
    public function testCompositeBelongsTo(string $strategy): void
    {
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $items = $OrderItems->newEntities([
            ['order' => ['tenant_id' => 1, 'id' => 42, 'name' => 'First']],
            ['order' => ['tenant_id' => 2, 'id' => 42, 'name' => 'Second']],
            ['tenant_id' => 2, 'order_id' => null],
        ]);

        $this->assertTrue(
            $OrderItems->saveMany($items)
        );

        $items = $OrderItems->find(
            contain: ['Orders' => ['strategy' => $strategy, 'fields' => ['name']]],
            autoFields: false
        )
            ->orderBy('OrderItems.id')
            ->toArray();

        $this->assertArraysAreIdentical(
            ['First', 'Second', null],
            array_map(
                static fn(Entity $item): string|null => $item->get('order')?->get('name'),
                $items
            )
        );
    }

    public function testCompositeBelongsToRepeatedKeys(): void
    {
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $items = $OrderItems->newEntities([
            ...array_fill(0, 1000, ['tenant_id' => 1, 'order_id' => 42]),
            ['tenant_id' => '1', 'order_id' => '42'],
        ], parse: false);

        $OrderItems->Orders->loadRelated($items, callback: function(SelectQuery $query): SelectQuery {
            $this->assertStringNotContainsString(
                ' OR ',
                $query->sql()
            );

            return $query;
        });
    }

    public function testCompositeFindRelatedLargeKeySet(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $OrderItems->insertQuery()
            ->values([
                ['tenant_id' => 1, 'order_id' => 1, 'name' => 'First'],
                ['tenant_id' => 2, 'order_id' => 1, 'name' => 'Other tenant'],
                ['tenant_id' => 1, 'order_id' => 1000, 'name' => 'Last'],
            ])
            ->execute();

        $orders = array_map(
            static fn(int $id): array => ['tenant_id' => 1, 'id' => $id],
            range(1, 1000)
        )
            |> $Orders->newEntities(...);

        $items = $Orders->OrderItems->findRelated($orders, orderBy: 'OrderItems.id');

        $this->assertArraysAreIdentical(
            ['First', 'Last'],
            $items->extract('name')->toArray()
        );
    }

    public function testCompositeFindRelatedMatchesExactPairs(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $OrderItems->insertQuery()
            ->values([
                ['tenant_id' => 1, 'order_id' => 42, 'name' => 'Keyboard'],
                ['tenant_id' => 2, 'order_id' => 42, 'name' => 'Mouse'],
                ['tenant_id' => 1, 'order_id' => 43, 'name' => 'Monitor'],
                ['tenant_id' => 2, 'order_id' => 43, 'name' => 'Cable'],
            ])
            ->execute();

        $orders = $Orders->newEntities([
            ['tenant_id' => 1, 'id' => 42],
            ['tenant_id' => 2, 'id' => 43],
            ['tenant_id' => 1],
        ]);

        $items = $Orders->OrderItems->findRelated($orders, orderBy: 'OrderItems.id');

        $this->assertArraysAreIdentical(
            ['Keyboard', 'Cable'],
            $items->extract('name')->toArray()
        );
    }

    #[DataProvider('multipleStrategyProvider')]
    public function testCompositeHasMany(string $strategy): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $orders = $Orders->newEntities([
            [
                'tenant_id' => 1,
                'id' => 42,
                'order_items' => [
                    ['name' => 'Keyboard'],
                    ['name' => 'Monitor'],
                ],
            ],
            [
                'tenant_id' => 2,
                'id' => 42,
                'order_items' => [
                    ['name' => 'Mouse'],
                    ['name' => 'Cable'],
                ],
            ],
        ]);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $orders = $Orders->find(contain: [
            'OrderItems' => [
                'strategy' => $strategy,
                'fields' => ['name'],
                'orderBy' => 'OrderItems.id',
                'limit' => 1,
                'offset' => 1,
            ],
        ])
            ->orderBy('Orders.tenant_id')
            ->toArray();

        $this->assertArraysAreIdentical(
            [['Monitor'], ['Cable']],
            array_map(
                static fn(Entity $order): array => array_map(
                    static fn(Entity $item): string => $item->get('name'),
                    $order->get('order_items')
                ),
                $orders
            )
        );
    }

    public function testCompositeHasManyAppend(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $order = $Orders->newEntity([
            'tenant_id' => 1,
            'id' => 42,
            'order_items' => [
                ['name' => 'Keyboard'],
            ],
        ]);

        $this->assertTrue(
            $Orders->save($order)
        );

        $order->set('order_items', [
            $OrderItems->newEntity(['name' => 'Mouse']),
        ]);

        $this->assertTrue(
            $Orders->save($order)
        );

        $items = $Orders->OrderItems->findRelated([$order], orderBy: 'OrderItems.id');

        $this->assertArraysAreIdentical(
            ['Keyboard', 'Mouse'],
            $items->extract('name')->toArray()
        );
    }

    public function testCompositeHasManyBatchCascade(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $Orders->OrderItems->setDependent(true);

        $orders = $Orders->newEntities([
            ...static::ORDERS_WITH_ITEMS,
            ['tenant_id' => 3, 'id' => 42, 'order_items' => [['name' => 'Monitor']]],
        ]);

        $Orders->saveManyOrFail($orders);

        $this->assertTrue(
            $Orders->deleteMany([$orders[2], $orders[0]], batchSize: 2)
        );

        $this->assertSame(
            ['Mouse'],
            $OrderItems->find()->all()->extract('name')->toList()
        );
    }

    public function testCompositeHasManyCascade(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $Orders->OrderItems->setDependent(true);

        $orders = $Orders->newEntities(static::ORDERS_WITH_ITEMS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $this->assertTrue(
            $Orders->delete($orders[0])
        );

        $this->assertArraysAreIdentical(
            ['Mouse'],
            $OrderItems->find()
                ->all()
                ->extract('name')
                ->toArray()
        );
    }

    public function testCompositeHasManyReplace(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $orders = $Orders->newEntities(static::ORDERS_WITH_ITEMS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $Orders->OrderItems->setSaveStrategy('replace');
        $orders[0]->set('order_items', []);

        $this->assertTrue(
            $Orders->save($orders[0])
        );

        $items = $OrderItems->find(orderBy: 'OrderItems.id')->toArray();

        $this->assertArraysAreIdentical(
            [
                ['tenant_id' => 1, 'order_id' => null],
                ['tenant_id' => 2, 'order_id' => 42],
            ],
            array_map(
                static fn(Entity $item): array => $item->extract(['tenant_id', 'order_id']),
                $items
            )
        );
    }

    #[DataProvider('singleStrategyProvider')]
    public function testCompositeHasOne(string $strategy): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $Orders->hasOne('Receipts', [
            'classAlias' => 'OrderItems',
            'foreignKey' => ['tenant_id', 'order_id'],
        ]);

        $orders = $Orders->newEntities([
            ['tenant_id' => 1, 'id' => 42, 'receipt' => ['name' => 'First']],
            ['tenant_id' => 2, 'id' => 42, 'receipt' => ['name' => 'Second']],
        ]);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $orders = $Orders->find(contain: ['Receipts' => ['strategy' => $strategy]])
            ->orderBy('Orders.tenant_id')
            ->toArray();

        $this->assertArraysAreIdentical(
            ['First', 'Second'],
            array_map(
                static fn(Entity $order): string => $order->get('receipt')->get('name'),
                $orders
            )
        );
    }

    public function testCompositeKeyCountMismatch(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Relationship binding and foreign keys must have the same number of columns.');

        $Orders = $this->modelRegistry->use('Orders');

        $Orders->OrderItems->setBindingKey('id');

        $Orders->find()
            ->innerJoinWith('OrderItems')
            ->sql();
    }

    public function testCompositeKeyCustomBinding(): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $Orders->OrderItems
            ->setBindingKey(['tenant_id', 'name'])
            ->setForeignKey(['tenant_id', 'name']);

        $orders = $Orders->newEntities([
            ['tenant_id' => 1, 'id' => 42, 'name' => 'A', 'order_items' => [['item_id' => 7]]],
            ['tenant_id' => 2, 'id' => 42, 'name' => 'A', 'order_items' => [['item_id' => 8]]],
        ]);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $orders = $Orders->find(
            contain: ['OrderItems' => ['fields' => ['item_id']]],
            autoFields: false
        )
            ->orderBy('Orders.tenant_id')
            ->toArray();

        $this->assertArraysAreIdentical(
            [7, 8],
            array_map(
                static fn(Entity $order): int => $order->get('order_items')[0]->get('item_id'),
                $orders
            )
        );
    }

    public function testCompositeKeyDuplicateColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Relationship key columns must be unique.');

        $Orders = $this->modelRegistry->use('Orders');
        $Orders->OrderItems->setForeignKey(['order_id', 'order_id']);
    }

    public function testCompositeKeyEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('A relationship key must be a non-empty list of columns.');

        $this->modelRegistry->use('Orders')->hasOne('Receipts', [
            'foreignKey' => [],
        ]);
    }

    public function testCompositeKeyEmptyColumn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Relationship key columns must be non-empty strings.');

        $Orders = $this->modelRegistry->use('Orders');
        $Orders->Products->setTargetForeignKey(['tenant_id', '']);
    }

    #[DataProvider('multipleStrategyProvider')]
    public function testCompositeManyToMany(string $strategy): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $orders = $Orders->newEntities(static::ORDERS_WITH_PRODUCTS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $OrderItems = $this->modelRegistry->use('OrderItems');

        $OrderItems->insertQuery()
            ->values([
                ['tenant_id' => 1, 'order_id' => 42, 'item_id' => null],
                ['tenant_id' => 2, 'order_id' => 42, 'item_id' => null],
            ])
            ->execute();

        $orders = $Orders->find(contain: [
            'Products' => [
                'strategy' => $strategy,
                'orderBy' => ['OrderItems.id' => 'DESC'],
                'limit' => 1,
            ],
        ])
            ->orderBy('Orders.tenant_id')
            ->toArray();

        $this->assertArraysAreIdentical(
            ['Keyboard', 'Mouse'],
            array_map(
                static fn(Entity $order): string => $order->get('products')[0]->get('name'),
                $orders
            )
        );

        $product = $orders[1]->get('products')[0];
        $joinData = $product->get('_joinData');

        $this->assertArraysAreIdentical(
            ['tenant_id' => 2, 'order_id' => 42, 'item_id' => 7],
            $joinData->extract(['tenant_id', 'order_id', 'item_id'])
        );
    }

    public function testCompositeManyToManyChangeKeys(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $relationship = $Orders->Products;

        $source = $relationship->getSourceRelationship();

        $this->assertArraysAreIdentical(
            [
                'bindingKey' => ['tenant_id', 'id'],
                'foreignKey' => ['tenant_id', 'order_id'],
            ],
            [
                'bindingKey' => $source->getBindingKey(),
                'foreignKey' => $source->getForeignKey(),
            ]
        );

        $relationship
            ->setBindingKey(['tenant_id', 'name'])
            ->setForeignKey(['tenant_id', 'name']);

        $source = $relationship->getSourceRelationship();

        $this->assertArraysAreIdentical(
            [
                'bindingKey' => ['tenant_id', 'name'],
                'foreignKey' => ['tenant_id', 'name'],
            ],
            [
                'bindingKey' => $source->getBindingKey(),
                'foreignKey' => $source->getForeignKey(),
            ]
        );
    }

    public function testCompositeManyToManyConflictingTenant(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Conflicting values for junction column `tenant_id`.');

        $Orders = $this->modelRegistry->use('Orders');
        $order = $Orders->newEntity([
            'tenant_id' => 1,
            'id' => 42,
            'products' => [
                ['tenant_id' => 2, 'id' => 7, 'name' => 'Mouse'],
            ],
        ]);

        $OrderItems = $this->modelRegistry->use('OrderItems');
        $Products = $Orders->Products->getTarget();

        try {
            $Orders->save($order);
        } finally {
            $this->assertSame(
                0,
                $Orders->find()->count()
            );

            $this->assertSame(
                0,
                $OrderItems->find()->count()
            );

            $this->assertSame(
                0,
                $Products->find()->count()
            );
        }
    }

    public function testCompositeManyToManyFindRelated(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $OrderItems = $this->modelRegistry->use('OrderItems');

        $order = $Orders->newEntity([
            'tenant_id' => 1,
            'id' => 42,
            'products' => [
                ['tenant_id' => 1, 'id' => 7, 'name' => 'Keyboard'],
            ],
        ]);

        $this->assertTrue(
            $Orders->save($order)
        );

        $OrderItems->insertQuery()
            ->values([
                ['tenant_id' => 1, 'order_id' => 42, 'item_id' => null],
                ['tenant_id' => 2, 'order_id' => 42, 'item_id' => 7],
            ])
            ->execute();

        $products = $Orders->Products->findRelated(
            [$order],
            orderBy: ['OrderItems.id' => 'DESC'],
            limit: 1
        );

        $this->assertArraysAreIdentical(
            ['Keyboard'],
            $products->extract('name')->toList()
        );
    }

    public function testCompositeManyToManyLoadRelatedStringKeys(): void
    {
        $Orders = $this->modelRegistry->use('Orders');
        $orders = $Orders->newEntities(static::ORDERS_WITH_PRODUCTS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $orders = $Orders->newEntities([
            ['id' => '42', 'tenant_id' => '2'],
            ['id' => 42, 'tenant_id' => '1'],
        ], parse: false);

        $Orders->Products->loadRelated($orders);

        $this->assertArraysAreIdentical(
            ['Mouse', 'Keyboard'],
            array_map(
                static fn(Entity $order): string => $order->get('products')[0]->get('name'),
                $orders
            )
        );

        $joinData = $orders[0]->get('products')[0]->get('_joinData');

        $this->assertArraysAreIdentical(
            ['tenant_id' => 2, 'order_id' => 42, 'item_id' => 7],
            $joinData->extract(['tenant_id', 'order_id', 'item_id'])
        );
    }

    public function testCompositeManyToManyMatching(): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $orders = $Orders->newEntities(static::ORDERS_WITH_PRODUCTS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $this->assertArraysAreIdentical(
            [1],
            $Orders->find()
                ->matching('Products', ['Products.name' => 'Keyboard'])
                ->all()
                ->extract('tenant_id')
                ->toArray()
        );
    }

    public function testCompositeManyToManyReplace(): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $orders = $Orders->newEntities(static::ORDERS_WITH_PRODUCTS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $orders[0]->set('products', []);

        $this->assertTrue(
            $Orders->save($orders[0])
        );

        $OrderItems = $this->modelRegistry->use('OrderItems');

        $this->assertArraysAreIdentical(
            [2],
            $OrderItems->find()
                ->all()
                ->extract('tenant_id')
                ->toArray()
        );
    }

    public function testCompositeMatching(): void
    {
        $Orders = $this->modelRegistry->use('Orders');

        $orders = $Orders->newEntities(static::ORDERS_WITH_ITEMS);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $this->assertArraysAreIdentical(
            [1],
            $Orders->find()
                ->matching('OrderItems', ['OrderItems.name' => 'Keyboard'])
                ->all()
                ->extract('tenant_id')
                ->toArray()
        );

        $this->assertArraysAreIdentical(
            [2],
            $Orders->find()
                ->notMatching('OrderItems', ['OrderItems.name' => 'Keyboard'])
                ->all()
                ->extract('tenant_id')
                ->toArray()
        );
    }
}
