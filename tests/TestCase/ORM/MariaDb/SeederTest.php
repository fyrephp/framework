<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\MariaDb;

use PHPUnit\Framework\TestCase;
use Tests\TestCase\ORM\Shared\SeederTestTrait;

final class SeederTest extends TestCase
{
    use MariaDbConnectionTrait;
    use SeederTestTrait;
}
