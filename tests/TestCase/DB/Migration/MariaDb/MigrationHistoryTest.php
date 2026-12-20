<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Migration\MariaDb;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\DB\Migration\Shared\MigrationHistoryTestTrait;

final class MigrationHistoryTest extends TestCase
{
    use MariaDbConnectionTrait;
    use MigrationHistoryTestTrait;
}
