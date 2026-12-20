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

    #[Override]
    protected function definition(): array
    {
        return [
            'name' => 'Ada',
        ];
    }
}
