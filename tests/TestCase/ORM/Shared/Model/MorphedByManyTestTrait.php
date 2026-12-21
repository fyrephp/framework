<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use InvalidArgumentException;

trait MorphedByManyTestTrait
{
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

        $this->assertSame(
            'item',
            $link->get('subject_type')
        );

        $this->assertSame(
            'Item',
            $link->get('subject')->get('name')
        );

        $this->assertSame(
            $tag->get('id'),
            $link->get('tag_id')
        );
    }
}
