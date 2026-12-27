<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;

trait SkipTestTrait
{
    public function testSkip(): void
    {
        $this->assertArraysAreIdentical(
            [
                3 => 4,
                4 => 5,
                5 => 6,
                6 => 7,
                7 => 8,
                8 => 9,
                9 => 10,
            ],
            Collection::range(1, 10)
                ->skip(3)
                ->toArray()
        );
    }

    public function testSkipArray(): void
    {
        $collection = new Collection(['a' => 1, 5 => null, 'b' => 3]);

        $this->assertArraysAreIdentical(
            [5 => null, 'b' => 3],
            $collection->skip(1)->toArray()
        );
    }

    public function testSkipOverflow(): void
    {
        $this->assertArraysAreIdentical(
            [],
            Collection::range(1, 10)
                ->skip(11)
                ->toArray()
        );
    }
}
