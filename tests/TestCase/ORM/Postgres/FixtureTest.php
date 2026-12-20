<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Postgres;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\FixtureTestTrait;

final class FixtureTest extends TestCase
{
    use FixtureTestTrait;
    use PostgresConnectionTrait;
}
