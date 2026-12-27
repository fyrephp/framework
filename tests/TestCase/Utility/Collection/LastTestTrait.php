<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;
use Generator;

trait LastTestTrait
{
    public function testLast(): void
    {
        $this->assertSame(
            10,
            Collection::range(1, 10)->last()
        );
    }

    public function testLastDuplicateKeys(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 'a' => 1;
            yield 'b' => 2;
            yield 'a' => 3;
        });

        $this->assertSame(
            3,
            $collection->last()
        );
    }

    public function testLastEmpty(): void
    {
        $this->assertNull(
            Collection::empty()->last()
        );
    }
}
