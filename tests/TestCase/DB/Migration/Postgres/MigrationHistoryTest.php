<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Migration\Postgres;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\DB\Migration\Shared\MigrationHistoryTestTrait;

final class MigrationHistoryTest extends TestCase
{
    use MigrationHistoryTestTrait;
    use PostgresConnectionTrait;
}
