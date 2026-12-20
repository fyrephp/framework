<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\MariaDb;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\FactoryTestTrait;

final class FactoryTest extends TestCase
{
    use FactoryTestTrait;
    use MariaDbConnectionTrait;
}
