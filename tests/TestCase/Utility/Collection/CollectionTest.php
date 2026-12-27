<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Closure;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\Core\Traits\StaticMacroTrait;
use Fyre\Utility\Collection;
use Generator;
use Override;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function class_uses;
use function json_encode;
use function serialize;
use function unserialize;

use const JSON_PRETTY_PRINT;

final class CollectionTest extends TestCase
{
    use AvgTestTrait;
    use CacheTestTrait;
    use ChunkTestTrait;
    use CollectTestTrait;
    use CombineTestTrait;
    use CountByTestTrait;
    use CountTestTrait;
    use DotTestTrait;
    use EachTestTrait;
    use EveryTestTrait;
    use ExceptTestTrait;
    use ExtractTestTrait;
    use FilterTestTrait;
    use FindLastTestTrait;
    use FindTestTrait;
    use FirstTestTrait;
    use FlattenTestTrait;
    use FlipTestTrait;
    use GroupByTestTrait;
    use IncludesTestTrait;
    use IndexByTestTrait;
    use IndexOfTestTrait;
    use IsEmptyTestTrait;
    use JoinTestTrait;
    use JsonSerializeTestTrait;
    use KeysTestTrait;
    use LastIndexOfTestTrait;
    use LastTestTrait;
    use ListNestedTestTrait;
    use MapTestTrait;
    use MaxTestTrait;
    use MedianTestTrait;
    use MergeTestTrait;
    use MinTestTrait;
    use NestTestTrait;
    use NoneTestTrait;
    use OnlyTestTrait;
    use PrintNestedTestTrait;
    use RandomValueTestTrait;
    use ReduceTestTrait;
    use RejectTestTrait;
    use ReverseTestTrait;
    use ShuffleTestTrait;
    use SkipTestTrait;
    use SkipUntilTestTrait;
    use SkipWhileTestTrait;
    use SomeTestTrait;
    use SortByTestTrait;
    use SortTestTrait;
    use SumOfTestTrait;
    use TakeTestTrait;
    use TakeUntilTestTrait;
    use TakeWhileTestTrait;
    use UniqueTestTrait;
    use ValuesTestTrait;
    use ZipTestTrait;

    public function testCountable(): void
    {
        $collection = new Collection([1, 2, 3, 4]);

        $this->assertCount(
            4,
            $collection
        );
    }

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(Collection::class)
        );
    }

    public function testIterable(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $test = [];
        foreach ($collection as $key => $value) {
            $test[$key] = $value;
        }

        $this->assertArraysAreIdentical(
            ['a' => 1, 'b' => ['c' => 2]],
            $test
        );
    }

    public function testIterableCustomIterator(): void
    {
        $collection = new class ([]) extends Collection
        {
            #[Override]
            public function getIterator(): Generator
            {
                if ($this->source instanceof Closure) {
                    yield from parent::getIterator();

                    return;
                }

                yield 3;
                yield 4;
            }
        };

        $this->assertFalse($collection->isEmpty());
        $this->assertCount(2, $collection);

        $this->assertSame(3, $collection->first());
        $this->assertSame(4, $collection->last());
        $this->assertContains($collection->randomValue(), [3, 4]);

        $this->assertTrue($collection->includes(3));
        $this->assertSame(1, $collection->indexOf(4));
        $this->assertSame(7, $collection->sumOf());

        $this->assertArraysAreIdentical(
            [3, 4],
            $collection->toList()
        );

        $this->assertArraysAreIdentical(
            [1 => 4],
            $collection->skip(1)->toArray()
        );

        $this->assertArraysAreIdentical(
            [3],
            $collection->take(1)->toArray()
        );
    }

    public function testIterableGenerator(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 'a' => 1;
            yield 'b' => ['c' => 2];
        });

        $test = [];
        foreach ($collection as $key => $value) {
            $test[$key] = $value;
        }

        $this->assertArraysAreIdentical(
            ['a' => 1, 'b' => ['c' => 2]],
            $test
        );
    }

    public function testJsonSerializable(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertSame(
            '{"a":1,"b":{"c":2}}',
            json_encode($collection)
        );
    }

    public function testJsonSerializableDeep(): void
    {
        $collection = new Collection(['a' => 1, 'b' => new Collection(['c' => 2])]);

        $this->assertSame(
            '{"a":1,"b":{"c":2}}',
            json_encode($collection)
        );
    }

    public function testMacro(): void
    {
        $this->assertEmpty(
            array_diff([MacroTrait::class, StaticMacroTrait::class], class_uses(Collection::class))
        );
    }

    public function testSerializable(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertSame(
            $collection->toArray(),
            unserialize(serialize($collection))->toArray()
        );
    }

    public function testToArrayArray(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertArraysAreIdentical(
            ['a' => 1, 'b' => ['c' => 2]],
            $collection->toArray()
        );
    }

    public function testToArrayGenerator(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 'a' => 1;
            yield 'b' => ['c' => 2];
        });

        $this->assertArraysAreIdentical(
            ['a' => 1, 'b' => ['c' => 2]],
            $collection->toArray()
        );
    }

    public function testToJson(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertSame(
            json_encode($collection->toArray(), JSON_PRETTY_PRINT),
            $collection->toJson()
        );
    }

    public function testToJsonDeep(): void
    {
        $collection = new Collection(['a' => 1, 'b' => new Collection(['c' => 2])]);

        $this->assertSame(
            json_encode($collection->toArray(), JSON_PRETTY_PRINT),
            $collection->toJson()
        );
    }

    public function testToListArray(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertArraysAreIdentical(
            [1, ['c' => 2]],
            $collection->toList()
        );
    }

    public function testToListGenerator(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 'a' => 1;
            yield 'b' => ['c' => 2];
        });

        $this->assertArraysAreIdentical(
            [1, ['c' => 2]],
            $collection->toList()
        );
    }

    public function testToString(): void
    {
        $collection = new Collection(['a' => 1, 'b' => ['c' => 2]]);

        $this->assertSame(
            json_encode($collection->toArray(), JSON_PRETTY_PRINT),
            $collection->__toString()
        );
    }

    public function testToStringDeep(): void
    {
        $collection = new Collection(['a' => 1, 'b' => new Collection(['c' => 2])]);

        $this->assertSame(
            json_encode($collection->toArray(), JSON_PRETTY_PRINT),
            $collection->__toString()
        );
    }
}
