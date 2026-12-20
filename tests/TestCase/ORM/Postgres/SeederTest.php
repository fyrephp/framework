<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Postgres;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\SeederTestTrait;

final class SeederTest extends TestCase
{
    use PostgresConnectionTrait;
    use SeederTestTrait;
}
