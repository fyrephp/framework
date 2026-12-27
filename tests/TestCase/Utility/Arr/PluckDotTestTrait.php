<?php
declare(strict_types=1);

namespace Tests\TestCase\Utility\Arr;

use Fyre\Utility\Arr;

trait PluckDotTestTrait
{
    public function testPluckDot(): void
    {
        $this->assertArraysAreIdentical(
            [1, 3],
            Arr::pluckDot([['b' => ['d' => 1]], ['b' => ['d' => 3]]], 'b.d')
        );
    }

    public function testPluckDotMissing(): void
    {
        $this->assertArraysAreIdentical(
            [1, null],
            Arr::pluckDot([['b' => ['d' => 1]], ['b' => 0]], 'b.d')
        );
    }

    public function testPluckDotNestedValues(): void
    {
        $rows = [
            'first' => ['items' => [['id' => 0]]],
            'second' => ['items' => []],
            'third' => ['items' => null],
            'fourth' => ['items' => [['id' => 4]]],
        ];

        $this->assertArraysAreIdentical(
            [0, null, null, 4],
            Arr::pluckDot($rows, 'items.0.id')
        );
    }
}
