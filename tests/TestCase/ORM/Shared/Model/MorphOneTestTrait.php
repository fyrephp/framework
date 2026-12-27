<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\ORM\Exceptions\OrmException;
use PHPUnit\Framework\Attributes\DataProvider;

trait MorphOneTestTrait
{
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

        $this->assertCount(
            2,
            $items
        );

        $this->assertSame(
            'item',
            $items[0]->get('note')->get('subject_type')
        );

        $this->assertNull(
            $items[1]->get('note')
        );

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

    public function testMorphOneInvalidInverse(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Relationship `Notes.Owner` must be a MorphTo.');

        $Items = $this->modelRegistry->use('Items');

        $Items->morphOne('Notes', ['inverse' => 'Owner']);

        $Items->find(contain: 'Notes')->toArray();
    }
}
