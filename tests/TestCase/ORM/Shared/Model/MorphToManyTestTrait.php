<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\ORM\Exceptions\OrmException;
use InvalidArgumentException;

trait MorphToManyTestTrait
{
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

        $this->assertSame(
            'item',
            $link->get('subject_type')
        );

        $this->assertSame(
            $item->get('id'),
            $link->get('subject_id')
        );

        $this->assertSame(
            $tag->get('id'),
            $link->get('tag_id')
        );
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

        $this->assertCount(
            1,
            $item->get('tags')
        );

        $this->assertCount(
            1,
            $tag->get('items')
        );

        $this->assertCount(
            1,
            $relationship->findRelated([$tag])
        );

        $this->assertSame(
            $Taggings,
            $relationship->getJunction()
        );

        $this->assertFalse(
            $Taggings->hasRelationship('Items')
        );
    }
}
