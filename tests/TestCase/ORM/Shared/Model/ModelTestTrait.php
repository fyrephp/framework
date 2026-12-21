<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared\Model;

use Fyre\DB\Connection;
use Fyre\ORM\Model;

trait ModelTestTrait
{
    use BelongsToCallbacksTestTrait;
    use BelongsToTestTrait;
    use CallbacksBelongsToTestTrait;
    use CallbacksHasManyTestTrait;
    use CallbacksHasOneTestTrait;
    use CallbacksManyToManyTestTrait;
    use CallbacksTestTrait;
    use CompositeRelationshipTestTrait;
    use ContainTestTrait;
    use HasManyCallbacksTestTrait;
    use HasManyTestTrait;
    use HasOneCallbacksTestTrait;
    use HasOneTestTrait;
    use JoinTestTrait;
    use LoadIntoTestTrait;
    use ManyToManyCallbacksTestTrait;
    use ManyToManyTestTrait;
    use MatchingTestTrait;
    use MorphedByManyTestTrait;
    use MorphManyTestTrait;
    use MorphOneTestTrait;
    use MorphToManyTestTrait;
    use MorphToTestTrait;
    use NewEntityTestTrait;
    use PatchEntityTestTrait;
    use QueryTestTrait;
    use RelationshipTestTrait;
    use SchemaTestTrait;
    use TransactionTestTrait;

    protected const SHARED_TAGGINGS = [
        ['subject_type' => 'item', 'subject_id' => 42, 'tag_id' => 1],
        ['subject_type' => 'post', 'subject_id' => 42, 'tag_id' => 1],
    ];

    protected const TAGGING_OPTIONS = [
        'through' => 'Taggings',
        'inverse' => 'Subject',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function multipleStrategyProvider(): array
    {
        return [
            'cte' => ['cte'],
            'select' => ['select'],
            'subquery' => ['subquery'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function singleStrategyProvider(): array
    {
        return [
            'join' => ['join'],
            'select' => ['select'],
        ];
    }

    public function testConnection(): void
    {
        $this->assertSame(
            $this->db,
            $this->modelRegistry->use('Test')->getConnection()
        );
    }

    public function testHasRelationship(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->hasOne('Alias', [
            'classAlias' => 'Items',
        ]);

        $this->assertTrue(isset($Items->Alias));
    }

    public function testRemoveRelationship(): void
    {
        $Items = $this->modelRegistry->use('Items');

        $Items->hasOne('Alias', [
            'classAlias' => 'Items',
        ]);

        $this->assertSame(
            $Items,
            $Items->removeRelationship('Alias')
        );

        $this->assertFalse(isset($Items->Alias));
    }

    public function testSetConnection(): void
    {
        $Items = $this->modelRegistry->use('Items');
        $connection = $this->createStub(Connection::class);

        $this->assertSame(
            $Items,
            $Items->setConnection($connection, Model::READ)
        );

        $this->assertSame(
            $connection,
            $Items->getConnection(Model::READ)
        );
    }
}
