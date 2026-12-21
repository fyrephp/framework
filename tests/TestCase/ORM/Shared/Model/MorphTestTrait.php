<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\Event\Event;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\RuleSet;
use Fyre\View\Form\EntityContext;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_contains;

trait MorphTestTrait
{
    protected const SHARED_TAGGINGS = [
        ['subject_type' => 'item', 'subject_id' => 42, 'tag_id' => 1],
        ['subject_type' => 'post', 'subject_id' => 42, 'tag_id' => 1],
    ];

    protected const TAGGING_OPTIONS = [
        'through' => 'Taggings',
        'inverse' => 'Subject',
    ];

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

    public function testHasMorph(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');
        $Items = $this->modelRegistry->use('Items');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Post']])
            ->execute();

        $Items->insertQuery()
            ->values([['id' => 42, 'name' => 'Item']])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'post', 'subject_id' => 42],
                ['subject_type' => 'item', 'subject_id' => 42],
                ['subject_type' => 'post', 'subject_id' => 99],
                ['subject_type' => null, 'subject_id' => null],
            ])
            ->execute();

        $query = $Notes->find();

        $visible = $query->hasMorph('Subject', [
            'post' => ['Posts.title' => 'Post'],
            'item' => ['Items.name' => 'Other'],
        ]);

        $this->assertSame(
            1,
            $query->where($visible)->count()
        );

        $query = $Notes->find();

        $this->assertSame(
            3,
            $query->where($query->expr()->not($visible))->count()
        );
    }

    public function testHasMorphInvalidType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Morph filter conditions must be indexed by type.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->find()
            ->hasMorph('Subject', ['post']);
    }

    public function testMorphCompositeKeys(): void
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

        $this->assertSame('First', $notes[0]->get('subject')->get('name'));
        $this->assertSame('Second', $notes[1]->get('subject')->get('name'));

        $this->assertTrue(
            $Orders->delete($orders[0])
        );

        $notes = $Notes->find()
            ->orderBy('Notes.name')
            ->toArray();

        $this->assertSame(1, $notes[0]->get('tenant_id'));
        $this->assertNull($notes[0]->get('subject_type'));
        $this->assertNull($notes[0]->get('subject_id'));

        $this->assertSame(2, $notes[1]->get('tenant_id'));
        $this->assertSame('order', $notes[1]->get('subject_type'));
        $this->assertSame(42, $notes[1]->get('subject_id'));
    }

    public function testMorphedByManyForeignKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The foreign key conflicts with the morph inverse.');

        $Tags = $this->modelRegistry->use('Tags');

        $relationship = $Tags->morphedByMany('Items', [
            ...static::TAGGING_OPTIONS,
            'targetForeignKey' => 'item_id',
        ]);

        $relationship->getInverse();
    }

    public function testMorphedByManyReplaceEmpty(): void
    {
        $Tags = $this->modelRegistry->use('Tags');
        $Taggings = $this->modelRegistry->use('Taggings');

        $Tags->morphedByMany('Items', static::TAGGING_OPTIONS);

        $Tags->insertQuery()
            ->values([['id' => 1, 'tag' => 'Shared']])
            ->execute();

        $Taggings->insertQuery()
            ->values(static::SHARED_TAGGINGS)
            ->execute();

        $tag = $Tags->find()->firstOrFail();
        $tag->set('items', []);

        $this->assertTrue(
            $Tags->save($tag)
        );

        $this->assertArraysAreIdentical(
            ['post'],
            $Taggings->find()
                ->all()
                ->extract('subject_type')
                ->toArray()
        );
    }

    public function testMorphedByManySave(): void
    {
        $Tags = $this->modelRegistry->use('Tags');
        $Taggings = $this->modelRegistry->use('Taggings');

        $Tags->morphedByMany('Items', static::TAGGING_OPTIONS);

        $tag = $Tags->newEntity([
            'tag' => 'Shared',
            'items' => [
                ['name' => 'Item'],
            ],
        ]);

        $this->assertTrue(
            $Tags->save($tag)
        );

        $link = $Taggings->find(contain: 'Subject')->firstOrFail();

        $this->assertSame('item', $link->get('subject_type'));
        $this->assertSame('Item', $link->get('subject')->get('name'));
        $this->assertSame($tag->get('id'), $link->get('tag_id'));
    }

    public function testMorphFormContextNewParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $note = $Notes->newEntity([
            'subject' => ['title' => 'Post'],
        ], associated: ['Subject' => ['type' => 'post']]);

        $context = $this->container->build(EntityContext::class, ['item' => $note]);

        $this->assertSame('hidden', $context->getType('subject.id'));
    }

    public function testMorphFormContextReassignedParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $note = $Notes->newEntity([
            'subject_type' => 'post',
            'subject_id' => 42,
        ]);

        $context = $this->container->build(EntityContext::class, ['item' => $note]);

        $this->assertSame('select', $context->getType('subject.user_id'));

        $note->set('subject', $Items->newEntity(['name' => 'Item']));

        $this->assertSame('text', $context->getType('subject.user_id'));
    }

    public function testMorphInvalidInverse(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Relationship `Notes.Owner` must be a MorphTo.');

        $Items = $this->modelRegistry->use('Items');

        $Items->morphOne('Notes', ['inverse' => 'Owner']);

        $Items->find(contain: 'Notes')->toArray();
    }

    public function testMorphJoinRejected(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('MorphTo relationships only support the select strategy.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->find(contain: [
            'Subject' => ['strategy' => 'join'],
        ]);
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

        $this->assertCount(1, $item->get('notes'));
        $this->assertSame('Item note', $item->get('notes')[0]->get('name'));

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

        $this->assertSame([], $item->get('notes'));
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

        $this->assertSame($expected, $queries);
    }

    #[DataProvider('singleStrategyProvider')]
    public function testMorphOne(string $strategy): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Notes = $this->modelRegistry->use('Notes');

        $Items->morphOne('Notes', ['inverse' => 'Subject']);

        $Items->insertQuery()
            ->values([['id' => 42], ['id' => 43]])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'post', 'subject_id' => 42],
                ['subject_type' => 'item', 'subject_id' => 42],
                ['subject_type' => 'post', 'subject_id' => 43],
            ])
            ->execute();

        $items = $Items->find(contain: ['Notes' => ['strategy' => $strategy]])
            ->orderBy('Items.id')
            ->toArray();

        $this->assertCount(2, $items);
        $this->assertSame('item', $items[0]->get('note')->get('subject_type'));
        $this->assertNull($items[1]->get('note'));

        $this->assertSame(
            1,
            $Items->find()
                ->matching('Notes')
                ->count()
        );

        $this->assertSame(
            1,
            $Items->find()
                ->notMatching('Notes')
                ->count()
        );
    }

    public function testMorphRequiresExplicitTypeForInput(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Nested morph data requires an explicit associated type.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->newEntity([
            'subject_type' => 'post',
            'subject' => ['title' => 'Post'],
        ]);
    }

    public function testMorphRollbackRestoresParentKeys(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $item = $Items->newEntity(['name' => 'Item']);
        $note = $Notes->newEmptyEntity()->set('subject', $item);

        $this->db->begin();

        try {
            $this->assertTrue(
                $Notes->save($note)
            );

            $this->assertSame('item', $note->get('subject_type'));
            $this->assertSame($item->get('id'), $note->get('subject_id'));
        } finally {
            $this->db->rollback();
        }

        $this->assertFalse($note->has('subject_type'));
        $this->assertFalse($note->has('subject_id'));
        $this->assertFalse($item->has('id'));
        $this->assertTrue($note->isDirty('subject'));
    }

    public function testMorphSoftDeleteAndRestore(): void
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

    public function testMorphToByType(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');
        $Items = $this->modelRegistry->use('Items');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Post']])
            ->execute();

        $Items->insertQuery()
            ->values([['id' => 42, 'name' => 'Item']])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'post', 'subject_id' => 42],
                ['subject_type' => 'item', 'subject_id' => 42],
                ['subject_type' => 'post', 'subject_id' => 42],
                ['subject_type' => 'item', 'subject_id' => 99],
                ['subject_type' => null, 'subject_id' => null],
            ])
            ->execute();

        $lookups = 0;

        $countLookup = static function() use (&$lookups): void {
            $lookups++;
        };

        $Items->getEventManager()->on('ORM.beforeFind', $countLookup);
        $Posts->getEventManager()->on('ORM.beforeFind', $countLookup);

        $notes = $Notes->find(autoFields: false)
            ->contain([
                'Subject' => [
                    'byType' => [
                        'post' => ['contain' => ['Comments']],
                        'item' => ['fields' => ['name']],
                    ],
                ],
            ])
            ->orderBy('Notes.id')
            ->toArray();

        $this->assertSame(2, $lookups);

        $post = $notes[0]->get('subject');
        $item = $notes[1]->get('subject');

        $this->assertSame('Post', $post->get('title'));
        $this->assertSame([], $post->get('comments'));
        $this->assertSame('Item', $item->get('name'));

        $this->assertSame($post, $notes[2]->get('subject'));
        $this->assertNull($notes[3]->get('subject'));
        $this->assertNull($notes[4]->get('subject'));

        $this->assertFalse($notes[0]->isDirty('subject'));
    }

    public function testMorphToClearParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $Notes->insertQuery()
            ->values([['subject_type' => 'post', 'subject_id' => 42]])
            ->execute();

        $note = $Notes->find()->firstOrFail();

        $note->set('subject', null);

        $this->assertTrue(
            $Notes->save($note)
        );

        $this->assertNull($note->get('subject_type'));
        $this->assertNull($note->get('subject_id'));
    }

    public function testMorphToDefaultForeignKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The morph type field must be distinct from the foreign key.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->morphTo('Owner', [
            'types' => ['post' => 'Posts'],
            'typeField' => 'owner_id',
        ]);
    }

    public function testMorphToFilteredParentRemainsLinked(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $Items->insertQuery()
            ->values([['id' => 42, 'name' => 'Hidden']])
            ->execute();

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'item', 'subject_id' => 42],
            ])
            ->execute();

        $note = $Notes->find(contain: [
            'Subject' => [
                'byType' => [
                    'item' => ['conditions' => ['Items.name' => 'Visible']],
                ],
            ],
        ])->firstOrFail();

        $this->assertNull($note->get('subject'));

        $note->set('name', 'Updated');

        $this->assertTrue(
            $Notes->save($note)
        );

        $note = $Notes->find(contain: 'Subject')->firstOrFail();

        $this->assertSame('Hidden', $note->get('subject')->get('name'));
    }

    public function testMorphToFindRelatedByType(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Post']])
            ->execute();

        $note = $Notes->newEntity(['subject_type' => 'post', 'subject_id' => 42]);

        $post = $Notes->Subject->findRelated([$note], byType: [
            'post' => ['contain' => 'Comments'],
        ])->first();

        $this->assertSame([], $post->get('comments'));
    }

    public function testMorphToInvalidByType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Morph contain options must be indexed by type.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->find(contain: [
            'Subject' => ['byType' => 'post'],
        ]);
    }

    public function testMorphToInvalidMap(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Morph model aliases must be unique.');

        $this->modelRegistry->use('Notes')
            ->morphTo('Owner', ['types' => ['post' => 'Posts', 'article' => 'Posts']]);
    }

    public function testMorphToLoadRelatedByType(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Post']])
            ->execute();

        $note = $Notes->newEntity(['subject_type' => 'post', 'subject_id' => 42]);

        $Notes->Subject->loadRelated([$note], byType: [
            'post' => ['contain' => 'Comments'],
        ]);

        $post = $note->get('subject');

        $this->assertSame([], $post->get('comments'));
    }

    public function testMorphToManyBindingKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The binding key conflicts with the morph inverse.');

        $Items = $this->modelRegistry->use('Items');

        $relationship = $Items->morphToMany('Tags', [
            ...static::TAGGING_OPTIONS,
            'bindingKey' => 'name',
        ]);

        $relationship->getInverse();
    }

    public function testMorphToManyConflictingType(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Conflicting values for the morph reference.');

        $Items = $this->modelRegistry->use('Items');

        $Items->morphToMany('Tags', static::TAGGING_OPTIONS);

        $item = $Items->newEntity([
            'name' => 'Item',
            'tags' => [
                [
                    'tag' => 'Shared',
                    '_joinData' => ['subject_type' => 'post'],
                ],
            ],
        ]);

        $Items->save($item);
    }

    public function testMorphToManySave(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->morphToMany('Tags', static::TAGGING_OPTIONS);

        $item = $Items->newEntity([
            'name' => 'Item',
            'tags' => [
                ['tag' => 'Shared'],
            ],
        ]);

        $this->assertTrue(
            $Items->save($item)
        );

        $tag = $item->get('tags')[0];
        $link = $tag->get('_joinData');

        $this->assertSame('item', $link->get('subject_type'));
        $this->assertSame($item->get('id'), $link->get('subject_id'));
        $this->assertSame($tag->get('id'), $link->get('tag_id'));
    }

    public function testMorphToManySharedJunction(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $Tags = $this->modelRegistry->use('Tags');
        $Taggings = $this->modelRegistry->use('Taggings');

        $Items->morphToMany('Tags', static::TAGGING_OPTIONS);
        $relationship = $Tags->morphedByMany('Items', static::TAGGING_OPTIONS);

        $Items->insertQuery()
            ->values([['id' => 42, 'name' => 'Item']])
            ->execute();

        $Tags->insertQuery()
            ->values([['id' => 1, 'tag' => 'Shared']])
            ->execute();

        $Taggings->insertQuery()
            ->values(static::SHARED_TAGGINGS)
            ->execute();

        $item = $Items->find(contain: 'Tags')->firstOrFail();
        $tag = $Tags->find(contain: 'Items')->firstOrFail();

        $this->assertCount(1, $item->get('tags'));
        $this->assertCount(1, $tag->get('items'));

        $this->assertCount(
            1,
            $relationship->findRelated([$tag])
        );

        $this->assertSame($Taggings, $relationship->getJunction());
        $this->assertFalse($Taggings->hasRelationship('Items'));
    }

    public function testMorphToReassignParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Items = $this->modelRegistry->use('Items');

        $Notes->insertQuery()
            ->values([['subject_type' => 'post', 'subject_id' => 42]])
            ->execute();

        $note = $Notes->find()->firstOrFail();
        $item = $Items->newEntity(['name' => 'Item']);

        $note->set('subject', $item);

        $this->assertTrue(
            $Notes->save($note)
        );

        $this->assertSame('item', $note->get('subject_type'));
        $this->assertSame($item->get('id'), $note->get('subject_id'));
    }

    public function testMorphToSaveParent(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $note = $Notes->newEntity([
            'subject' => ['title' => 'Post'],
        ], associated: ['Subject' => ['type' => 'post']]);

        $this->assertTrue(
            $Notes->save($note)
        );

        $this->assertSame('post', $note->get('subject_type'));
        $this->assertSame($note->get('subject')->get('id'), $note->get('subject_id'));
    }

    public function testMorphToSetForeignKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The morph type field must be distinct from the foreign key.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->Subject->setForeignKey(['tenant_id', 'subject_type']);
    }

    public function testMorphToUnknownType(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Unknown type `unknown` for morph relationship `Subject`.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->insertQuery()
            ->values([
                ['subject_type' => 'unknown', 'subject_id' => 42],
            ])
            ->execute();

        $Notes->find(contain: 'Subject')->toArray();
    }
}
