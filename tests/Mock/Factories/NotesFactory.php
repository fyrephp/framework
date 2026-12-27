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
    public function withOwner(): static
    {
        $factory = clone $this;
        $factory->associated = 'Subject.Owner';

        return $factory;
    }

    #[Override]
    protected function definition(): array
    {
        return [];
    }
}
