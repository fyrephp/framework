<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Sqlite;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\SeederTestTrait;

final class SeederTest extends TestCase
{
    use SeederTestTrait;
    use SqliteConnectionTrait;
}
