<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;
use Generator;

trait CacheTestTrait
{
    public function testCache(): void
    {
        $i = 1;
        $collection1 = new Collection(static function() use (&$i): Generator {
            yield 'a' => $i++;
            yield 'b' => $i++;
        });

        $collection2 = $collection1->cache();

        $this->assertArraysAreIdentical(
            ['a' => 1, 'b' => 2],
            $collection1->toArray()
        );

        $this->assertArraysAreIdentical(
            ['a' => 3, 'b' => 4],
            $collection1->toArray()
        );

        $this->assertArraysAreIdentical(
            ['a' => 5, 'b' => 6],
            $collection2->toArray()
        );

        $this->assertArraysAreIdentical(
            [5, 6],
            $collection2->toList()
        );
    }

    public function testCacheInterleavedIteration(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 'a' => 1;
            yield 'b' => null;
            yield 'a' => 3;
        });

        $cached = $collection->cache();
        $iterator = $cached->getIterator();
        $iterator->rewind();

        $this->assertSame('a', $iterator->key());
        $this->assertSame(1, $iterator->current());

        $this->assertArraysAreIdentical(
            [1, null, 3],
            $cached->toList()
        );

        $iterator->next();

        $this->assertSame('b', $iterator->key());
        $this->assertNull($iterator->current());

        $iterator->next();

        $this->assertSame('a', $iterator->key());
        $this->assertSame(3, $iterator->current());
    }
}
