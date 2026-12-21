<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Sqlite\Traits;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\Traits\TreeTestTrait;
use Tests\TestCase\ORM\Sqlite\SqliteConnectionTrait;

final class TreeTest extends TestCase
{
    use SqliteConnectionTrait;
    use TreeTestTrait;
}
