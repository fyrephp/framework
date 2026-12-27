<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Collection;

use Fyre\Utility\Collection;
use Generator;

trait TakeTestTrait
{
    public function testTake(): void
    {
        $this->assertArraysAreIdentical(
            [1, 2, 3],
            Collection::range(1, 10)
                ->take(3)
                ->toArray()
        );
    }

    public function testTakeArray(): void
    {
        $collection = new Collection(['a' => 1, 5 => null, 'b' => 3]);

        $this->assertArraysAreIdentical(
            ['a' => 1, 5 => null],
            $collection->take(2)->toArray()
        );
    }

    public function testTakeLazy(): void
    {
        $read = 0;

        $collection = new Collection(static function() use (&$read): Generator {
            while (true) {
                yield ++$read;
            }
        });

        $this->assertSame(
            [],
            $collection->take(0)->toArray()
        );

        $this->assertSame(0, $read);

        $this->assertSame(
            [1, 2],
            $collection->take(2)->toArray()
        );

        $this->assertSame(2, $read);
    }

    public function testTakeNegative(): void
    {
        $this->assertArraysAreIdentical(
            [
                7 => 8,
                8 => 9,
                9 => 10,
            ],
            Collection::range(1, 10)
                ->take(-3)
                ->toArray()
        );
    }

    public function testTakeOverflow(): void
    {
        $this->assertArraysAreIdentical(
            [1, 2, 3],
            Collection::range(1, 10)
                ->take(3)
                ->take(4)
                ->toArray()
        );
    }
}
