<?php
declare(strict_types=1);

namespace Tests\Mock\Factories;

use Fyre\ORM\Factory;
use Override;
use Tests\Mock\Entities\User;

/**
 * @extends Factory<User>
 */
class UsersFactory extends Factory
{
    #[Override]
    protected array|string|null $associated = 'Posts.Comments';

    public function withNotes(): static
    {
        $factory = clone $this;
        $factory->associated = 'Notes.Subject';

        return $factory;
    }

    #[Override]
    protected function definition(): array
    {
        return [
            'name' => 'Ada',
        ];
    }
}
