<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;
use Generator;

trait OnlyTestTrait
{
    public function testOnly(): void
    {
        $this->assertArraysAreIdentical(
            [
                4 => 5,
                6 => 7,
                8 => 9,
            ],
            Collection::range(1, 10)
                ->only([4, 6, 8, 10])
                ->toArray()
        );
    }

    public function testOnlyStrictKeys(): void
    {
        $collection = new Collection(static function(): Generator {
            yield 1 => 'integer';
            yield '1' => 'string';
        });

        $this->assertArraysAreIdentical(
            ['string'],
            $collection->only(['1'])->toList()
        );
    }
}
