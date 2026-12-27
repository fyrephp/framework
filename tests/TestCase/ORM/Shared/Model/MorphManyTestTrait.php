<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\Event\Event;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\RuleSet;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_contains;

trait MorphManyTestTrait
{
    /**
     * @return array<string, array{bool, int}>
     */
    public static function morphOwnershipProvider(): array
    {
        return [
            'unchanged children' => [false, 0],
            'updated children' => [true, 1],
        ];
    }

    #[DataProvider('multipleStrategyProvider')]
    public function testMorphMany(string $strategy): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphMany('Notes', [
            'inverse' => 'Subject',
            'saveStrategy' => 'replace',
            'dependent' => true,
        ]);

        $item = $Items->newEntity([
            'name' => 'Item',
            'notes' => [
                ['name' => 'Item note'],
            ],
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $Notes->insertQuery()
            ->values([
                ['name' => 'Post note', 'subject_type' => 'post', 'subject_id' => $item->get('id')],
            ])
            ->execute();

        $item = $Items->find(contain: [
            'Notes' => ['strategy' => $strategy],
        ])->firstOrFail();

        $this->assertCount(
            1,
            $item->get('notes')
        );

        $this->assertSame(
            'Item note',
            $item->get('notes')[0]->get('name')
        );

        $item->set('notes', []);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertArraysAreIdentical(
            ['post'],
            $Notes->find()
                ->all()
                ->extract('subject_type')
                ->toArray()
        );
    }

    public function testMorphManyAssociativeChildren(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $item = $Items->newEntity(['name' => 'Item']);
        $item->set('notes', [
            'first' => $Notes->newEntity(['name' => 'First']),
            1 => $Notes->newEntity(['name' => 'Second']),
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertSame(
            2,
            $Notes->find(conditions: [
                'subject_type' => 'item',
                'subject_id' => $item->get('id'),
            ])->count()
        );
    }

    public function testMorphManyCallbackCannotChangeType(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $Items->insertQuery()
            ->values([['id' => 42]])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'post', 'subject_id' => 42],
            ])
            ->execute();

        $item = $Items->find(contain: [
            'Notes' => [
                'callback' => static fn(SelectQuery $query): SelectQuery => $query->where([], true),
            ],
        ])->firstOrFail();

        $this->assertSame(
            [],
            $item->get('notes')
        );
    }

    public function testMorphManyCannotClaimExistingChild(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Conflicting values for the morph reference.');

        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $Notes->insertQuery()
            ->values([
                ['id' => 41, 'subject_type' => 'item', 'subject_id' => 1],
                ['id' => 42, 'subject_type' => 'post', 'subject_id' => 1],
            ])
            ->execute();

        $item = $Items->newEntity([
            'id' => 1,
            'name' => 'Item',
            'notes' => [
                ['id' => 41],
                ['id' => 42],
            ],
        ]);

        $Items->save($item);
    }

    public function testMorphManyCompositeKeys(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Orders = $this->modelRegistry->use('Orders');

        $Notes->removeRelationship('Subject')
            ->morphTo('Subject', [
                'types' => ['order' => 'Orders'],
                'foreignKey' => ['tenant_id', 'subject_id'],
            ]);

        $Notes->getRules()
            ->add(RuleSet::existsIn(['tenant_id', 'subject_id'], 'Subject'));

        $Orders->morphMany('Notes', ['inverse' => 'Subject']);

        $orders = $Orders->newEntities([
            ['tenant_id' => 1, 'id' => 42, 'name' => 'First', 'notes' => [['name' => 'A']]],
            ['tenant_id' => 2, 'id' => 42, 'name' => 'Second', 'notes' => [['name' => 'B']]],
        ]);

        $this->assertTrue(
            $Orders->saveMany($orders)
        );

        $notes = $Notes->find(contain: 'Subject')
            ->orderBy('Notes.tenant_id')
            ->toArray();

        $this->assertSame(
            'First',
            $notes[0]->get('subject')->get('name')
        );

        $this->assertSame(
            'Second',
            $notes[1]->get('subject')->get('name')
        );

        $this->assertTrue(
            $Orders->delete($orders[0])
        );

        $notes = $Notes->find()
            ->orderBy('Notes.name')
            ->toArray();

        $this->assertSame(
            1,
            $notes[0]->get('tenant_id')
        );

        $this->assertNull(
            $notes[0]->get('subject_type')
        );

        $this->assertNull(
            $notes[0]->get('subject_id')
        );

        $this->assertSame(
            2,
            $notes[1]->get('tenant_id')
        );

        $this->assertSame(
            'order',
            $notes[1]->get('subject_type')
        );

        $this->assertSame(
            42,
            $notes[1]->get('subject_id')
        );
    }

    public function testMorphManyForeignKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The foreign key conflicts with the morph inverse.');

        $Items = $this->modelRegistry->use('Items');

        $relationship = $Items->morphMany('Notes', [
            'inverse' => 'Subject',
            'foreignKey' => 'item_id',
        ]);

        $relationship->getInverse();
    }

    public function testMorphManyLoadRelatedStringKey(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $relationship = $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $Notes->insertQuery()
            ->values([['id' => 42, 'subject_type' => 'item', 'subject_id' => 1]])
            ->execute();

        $item = $Items->newEntity(['id' => '1', 'name' => 'Item'], parse: false);

        $relationship->loadRelated([$item]);

        $this->assertCount(
            1,
            $item->get('notes')
        );

        $this->assertSame(
            42,
            $item->get('notes')[0]->get('id')
        );
    }

    #[DataProvider('morphOwnershipProvider')]
    public function testMorphManyOwnershipQueries(bool $updateChildren, int $expected): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $Items->insertQuery()
            ->values([['id' => 42]])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'item', 'subject_id' => 42],
                ['subject_type' => 'item', 'subject_id' => 42],
            ])
            ->execute();

        $item = $Items->find(contain: 'Notes')->firstOrFail();
        $item->set('name', 'Updated');

        if ($updateChildren) {
            $notes = $item->get('notes');

            foreach ($notes as $note) {
                $note->set('name', 'Updated');
            }
        }

        $queries = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$queries): void {
            if (str_contains($sql, 'subject_type')) {
                $queries++;
            }
        });

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertSame(
            $expected,
            $queries
        );
    }

    public function testMorphManySaveExistingChildWithStringKey(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphMany('Notes', ['inverse' => 'Subject']);

        $Notes->insertQuery()
            ->values([['id' => 42, 'subject_type' => 'item', 'subject_id' => 1]])
            ->execute();

        $item = $Items->newEntity(['id' => 1, 'name' => 'Item']);
        $note = $Notes->newEntity(['id' => '42', 'name' => 'Updated'], parse: false);
        $item->set('notes', [$note]);

        $this->assertTrue(
            $Items->save($item)
        );

        $this->assertSame(
            'Updated',
            $Notes->get(42)?->get('name')
        );
    }

    public function testMorphManySoftDeleteAndRestore(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Categories = $this->modelRegistry->use('Categories');

        $Notes->removeRelationship('Subject')
            ->morphTo('Subject', [
                'types' => [
                    'category' => 'Categories',
                    'item' => 'Items',
                ],
            ]);

        $Categories->morphMany('Notes', [
            'inverse' => 'Subject',
            'dependent' => true,
        ]);

        $category = $Categories->newEntity(['name' => 'Category']);

        $this->assertTrue(
            $Categories->save($category)
        );

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'category', 'subject_id' => $category->get('id')],
                ['subject_type' => 'item', 'subject_id' => $category->get('id')],
            ])
            ->execute();

        $this->assertTrue(
            $Categories->delete($category)
        );

        $this->assertArraysAreIdentical(
            ['item'],
            $Notes->find()
                ->all()
                ->extract('subject_type')
                ->toArray()
        );

        $this->assertTrue(
            $Categories->restore($category)
        );

        $this->assertSame(
            2,
            $Notes->find()->count()
        );
    }
}
