<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\Event\Event;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Queries\SelectQuery;
use InvalidArgumentException;

use function str_contains;

trait MorphToTestTrait
{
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

        $query = $Notes->find();

        // @phpstan-ignore argument.type
        $query->hasMorph('Subject', ['post']);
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

        $this->assertSame(
            2,
            $lookups
        );

        $post = $notes[0]->get('subject');
        $item = $notes[1]->get('subject');

        $this->assertSame(
            'Post',
            $post->get('title')
        );

        $this->assertSame(
            [],
            $post->get('comments')
        );

        $this->assertSame(
            'Item',
            $item->get('name')
        );

        $this->assertSame(
            $post,
            $notes[2]->get('subject')
        );

        $this->assertNull(
            $notes[3]->get('subject')
        );

        $this->assertNull(
            $notes[4]->get('subject')
        );

        $this->assertFalse(
            $notes[0]->isDirty('subject')
        );
    }

    public function testMorphToChunkedContain(): void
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
            ])
            ->execute();

        $notes = $Notes->find(contain: 'Subject', orderBy: 'Notes.id')
            ->disableBuffering(chunkSize: 3)
            ->toArray();

        $this->assertSame(
            'Post',
            $notes[0]->get('subject')->get('title')
        );

        $this->assertSame(
            'Item',
            $notes[1]->get('subject')->get('name')
        );

        $this->assertSame(
            $notes[0]->get('subject'),
            $notes[2]->get('subject')
        );

        $this->assertNull(
            $notes[3]->get('subject')
        );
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

        $this->assertNull(
            $note->get('subject_type')
        );

        $this->assertNull(
            $note->get('subject_id')
        );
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

        $this->assertNull(
            $note->get('subject')
        );

        $note->set('name', 'Updated');

        $this->assertTrue(
            $Notes->save($note)
        );

        $note = $Notes->find(contain: 'Subject')->firstOrFail();

        $this->assertSame(
            'Hidden',
            $note->get('subject')->get('name')
        );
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

        $this->assertNotNull(
            $post
        );

        $this->assertSame(
            [],
            $post->get('comments')
        );
    }

    public function testMorphToFindRelatedCallback(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Draft']])
            ->execute();

        $note = $Notes->newEntity(['subject_type' => 'post', 'subject_id' => 42]);

        $byType = [
            'post' => [
                'callback' => static fn(SelectQuery $query): SelectQuery => $query->where([
                    'Posts.title' => 'Published',
                ]),
            ],
        ];

        $this->assertCount(
            0,
            $Notes->Subject->findRelated([$note], byType: $byType)
        );

        $Notes->Subject->loadRelated([$note], byType: $byType);

        $this->assertNull(
            $note->get('subject')
        );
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

    public function testMorphToJoinRejected(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('MorphTo relationships only support the select strategy.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->find(contain: [
            'Subject' => ['strategy' => 'join'],
        ]);
    }

    public function testMorphToLoadRelatedByType(): void
    {
        $Notes = $this->modelRegistry->use('Notes');
        $Posts = $this->modelRegistry->use('Posts');

        $Posts->insertQuery()
            ->values([['id' => 42, 'title' => 'Post']])
            ->execute();

        $note = $Notes->newEntity(['subject_type' => 'post', 'subject_id' => 42]);

        $Notes->Subject->loadRelated([$note], $Notes->find(), byType: [
            'post' => ['contain' => 'Comments'],
        ]);

        $post = $note->get('subject');

        $this->assertSame(
            [],
            $post->get('comments')
        );
    }

    public function testMorphToOwnershipBatchesKeys(): void
    {
        $Notes = $this->modelRegistry->use('Notes');

        $references = [];

        for ($id = 1; $id <= 501; $id++) {
            $references[] = [
                'entity' => $Notes->newEntity(['id' => $id]),
                'values' => ['subject_type' => 'item', 'subject_id' => 1],
            ];
        }

        $queries = 0;

        $this->db->getEventManager()->on('Db.query', static function(Event $event, string $sql) use (&$queries): void {
            if (str_contains($sql, 'Notes__subject_type')) {
                $queries++;
            }
        });

        $Notes->Subject->checkOwnership($references);

        $this->assertSame(
            2,
            $queries
        );
    }

    public function testMorphToOwnershipChecksRepeatedKeys(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Conflicting values for the morph reference.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->insertQuery()
            ->values([['id' => 42, 'subject_type' => 'item', 'subject_id' => 1]])
            ->execute();

        $Notes->Subject->checkOwnership([
            [
                'entity' => $Notes->newEntity(['id' => 42]),
                'values' => ['subject_type' => 'item', 'subject_id' => 1],
            ],
            [
                'entity' => $Notes->newEntity(['id' => '42'], parse: false),
                'values' => ['subject_type' => 'post', 'subject_id' => 1],
            ],
        ]);
    }

    public function testMorphToOwnershipRejectsUnmatchedRow(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Unable to match the stored row to a morph reference.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->insertQuery()
            ->values([['id' => 42, 'subject_type' => 'item', 'subject_id' => 1]])
            ->execute();

        $note = $Notes->newEntity(['id' => '042'], parse: false);

        $Notes->Subject->checkOwnership([
            [
                'entity' => $note,
                'values' => ['subject_type' => 'item', 'subject_id' => 1],
            ],
        ]);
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

        $this->assertSame(
            'item',
            $note->get('subject_type')
        );

        $this->assertSame(
            $item->get('id'),
            $note->get('subject_id')
        );
    }

    public function testMorphToRequiresExplicitTypeForInput(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Nested morph data requires an explicit associated type.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->newEntity([
            'subject_type' => 'post',
            'subject' => ['title' => 'Post'],
        ]);
    }

    public function testMorphToRollbackRestoresParentKeys(): void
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

            $this->assertSame(
                'item',
                $note->get('subject_type')
            );

            $this->assertSame(
                $item->get('id'),
                $note->get('subject_id')
            );
        } finally {
            $this->db->rollback();
        }

        $this->assertFalse(
            $note->has('subject_type')
        );

        $this->assertFalse(
            $note->has('subject_id')
        );

        $this->assertFalse(
            $item->has('id')
        );

        $this->assertTrue(
            $note->isDirty('subject')
        );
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

        $this->assertSame(
            'post',
            $note->get('subject_type')
        );

        $this->assertSame(
            $note->get('subject')->get('id'),
            $note->get('subject_id')
        );
    }

    public function testMorphToSetForeignKeyConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The morph type field must be distinct from the foreign key.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->Subject->setForeignKey(['tenant_id', 'subject_type']);
    }

    public function testMorphToTypeCallbackInvalidAssociation(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Model `Items` does not have a relationship to `Comments`.');

        $Notes = $this->modelRegistry->use('Notes');

        $Notes->newEntity(
            ['subject' => ['name' => 'Item']],
            associated: [
                'Subject' => [
                    'type' => static fn(array $data): string => 'item',
                    'associated' => ['Comments'],
                ],
            ]
        );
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
