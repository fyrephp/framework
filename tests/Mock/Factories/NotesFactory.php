<?php
declare(strict_types=1);

namespace Tests\Mock\Factories;

use Fyre\ORM\Entity;
use Fyre\ORM\Factory;
use Override;

/**
 * @extends Factory<Entity>
 */
class NotesFactory extends Factory
{
    #[Override]
    protected function definition(): array
    {
        return [];
    }
}
