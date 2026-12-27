<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;
use Generator;

trait ExceptTestTrait
{
    public function testExcept(): void
    {
        $this->assertArraysAreIdentical(
            [
                0 => 1,
                1 => 2,
                2 => 3,
                3 => 4,
                5 => 6,
                7 => 8,
                9 => 10,
            ],
            Collection::range(1, 10)
                ->except([4, 6, 8, 10])
                ->toArray()
        );
    }

    public function testExceptStrictKeys(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 1 => 'integer';
            yield '1' => 'string';
        });

        $this->assertArraysAreIdentical(
            ['integer'],
            $collection->except(['1'])->toList()
        );
    }
}
