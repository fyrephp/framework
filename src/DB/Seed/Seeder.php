<?php
declare(strict_types=1);

namespace Fyre\DB\Seed;

use Fyre\Core\Traits\DebugTrait;

/**
 * Defines a repeatable application data setup step.
 *
 * Declare dependencies, including other factories or the SeederRunner, in the constructor.
 */
abstract class Seeder
{
    use DebugTrait;

    /**
     * Seeds application data. Throw on failure to stop the run.
     */
    abstract public function run(): void;
}
