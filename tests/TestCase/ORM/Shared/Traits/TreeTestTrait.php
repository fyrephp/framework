<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Traits;

use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use PHPUnit\Framework\Attributes\DataProvider;

trait TreeTestTrait
{
    protected const CATEGORIES = [
        ['id' => 1, 'parent_id' => null, 'name' => 'Books'],
        ['id' => 2, 'parent_id' => 1, 'name' => 'Fiction'],
        ['id' => 3, 'parent_id' => 1, 'name' => 'History'],
        ['id' => 4, 'parent_id' => 2, 'name' => 'Fantasy'],
        ['id' => 5, 'parent_id' => null, 'name' => 'Ebooks'],
    ];

    /**
     * @return array<string, array{int, bool, string[]}>
     */
    public static function findAncestorsProvider(): array
    {
        return [
            'root' => [1, false, []],
            'leaf' => [4, false, ['Books', 'Fiction']],
            'include self' => [4, true, ['Books', 'Fiction', 'Fantasy']],
            'missing node' => [99, true, []],
        ];
    }

    /**
     * @return array<string, array{int, bool, string[]}>
     */
    public static function findDescendantsProvider(): array
    {
        return [
            'root' => [1, false, ['Fiction', 'History', 'Fantasy']],
            'leaf' => [4, false, []],
            'include self' => [2, true, ['Fiction', 'Fantasy']],
            'missing node' => [99, true, []],
        ];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('findAncestorsProvider')]
    public function testFindAncestors(int $id, bool $includeSelf, array $expected): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $ancestors = $Categories->findAncestors($id, $includeSelf, orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            $expected,
            $ancestors->extract('name')->toList()
        );
    }

    public function testFindChildren(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $children = $Categories->findChildren(1, orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            ['Fiction', 'History'],
            $children->extract('name')->toList()
        );
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('findDescendantsProvider')]
    public function testFindDescendants(int $id, bool $includeSelf, array $expected): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $descendants = $Categories->findDescendants($id, $includeSelf, orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            $expected,
            $descendants->extract('name')->toList()
        );
    }

    public function testFindDescendantsFiltered(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $query = $Categories->findDescendants(
            1,
            fields: ['name'],
            conditions: ['Branch.name' => 'Fantasy'],
            alias: 'Branch'
        );

        $this->assertSame(
            'Fantasy',
            $query->first()?->get('name')
        );
    }

    public function testFindRoots(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $roots = $Categories->findChildren(orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            ['Books', 'Ebooks'],
            $roots->extract('name')->toList()
        );
    }

    public function testMoveBranch(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $fiction = $Categories->get(2);

        $this->assertInstanceOf(
            Entity::class,
            $fiction
        );

        $fiction->set('parent_id', 5);

        $this->assertTrue(
            $Categories->save($fiction)
        );

        $books = $Categories->findDescendants(1)->all();
        $ebooks = $Categories->findDescendants(5, orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            ['History'],
            $books->extract('name')->toList()
        );

        $this->assertArraysAreIdentical(
            ['Fiction', 'Fantasy'],
            $ebooks->extract('name')->toList()
        );
    }

    public function testMoveToRoot(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $fiction = $Categories->get(2);

        $this->assertInstanceOf(
            Entity::class,
            $fiction
        );

        $fiction->set('parent_id', null);

        $this->assertTrue(
            $Categories->save($fiction)
        );

        $this->assertSame(
            0,
            $Categories->findAncestors(2)->count()
        );
    }

    public function testSaveCycle(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $books = $Categories->get(1);

        $this->assertInstanceOf(
            Entity::class,
            $books
        );

        $books->set('parent_id', 4);

        $this->assertFalse(
            $Categories->save($books)
        );

        $this->assertArraysAreIdentical(
            ['The parent must exist and cannot be the node itself or one of its descendants.'],
            $books->getError('parent_id')
        );

        $roots = $Categories->findChildren(orderBy: 'id')->all();

        $this->assertArraysAreIdentical(
            ['Books', 'Ebooks'],
            $roots->extract('name')->toList()
        );
    }

    public function testSaveMissingParent(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $category = $Categories->newEntity([
            'id' => 6,
            'parent_id' => 99,
            'name' => 'Mystery',
        ]);

        $this->assertFalse(
            $Categories->save($category)
        );

        $this->assertNull(
            $Categories->get(6)
        );
    }

    public function testSaveSelfParent(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $category = $Categories->get(2);

        $this->assertInstanceOf(
            Entity::class,
            $category
        );

        $category->set('parent_id', 2);

        $this->assertFalse(
            $Categories->save($category)
        );

        $this->assertSame(
            1,
            $Categories->get(2)?->get('parent_id')
        );
    }

    public function testTreeCompositePrimaryKey(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Tree models require a single primary key column.');

        $Categories = $this->modelRegistry->use('Categories');

        $Categories->setTable('composite_items');

        $Categories->findAncestors(1);
    }

    public function testTreeCustomParentField(): void
    {
        $Folders = $this->modelRegistry->use('Folders');

        $folders = $Folders->newEntities([
            ['code' => 'docs'],
            ['code' => 'orm', 'parent_code' => 'docs'],
            ['code' => 'traits', 'parent_code' => 'orm'],
        ]);

        $this->assertTrue(
            $Folders->saveMany($folders)
        );

        $descendants = $Folders->findDescendants('docs', orderBy: 'code')->all();

        $this->assertArraysAreIdentical(
            ['orm', 'traits'],
            $descendants->extract('code')->toList()
        );

        $folders[0]->set('parent_code', 'traits');

        $this->assertFalse(
            $Folders->save($folders[0])
        );
    }

    public function testTreeSoftDelete(): void
    {
        $Categories = $this->modelRegistry->use('Categories');

        $Categories->insertQuery()
            ->values(static::CATEGORIES)
            ->execute();

        $fiction = $Categories->get(2);

        $this->assertInstanceOf(
            Entity::class,
            $fiction
        );

        $this->assertTrue(
            $Categories->delete($fiction)
        );

        $descendants = $Categories->findDescendants(1)->all();
        $ancestors = $Categories->findAncestors(4)->all();

        $this->assertArraysAreIdentical(
            ['History'],
            $descendants->extract('name')->toList()
        );

        $this->assertCount(
            0,
            $ancestors
        );

        $withDeleted = $Categories->findDescendants(1, orderBy: 'id', deleted: true)->all();

        $this->assertArraysAreIdentical(
            ['Fiction', 'History', 'Fantasy'],
            $withDeleted->extract('name')->toList()
        );
    }
}
