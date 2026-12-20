<?php
declare(strict_types=1);

namespace Tests\Mock\Factories;

use Fyre\ORM\Factory;
use Override;
use Tests\Mock\Entities\Post;

/**
 * @extends Factory<Post>
 */
class PostsFactory extends Factory
{
    public function published(): static
    {
        return $this->state(['content' => 'Published']);
    }

    #[Override]
    protected function definition(): array
    {
        return [
            'title' => 'Example post',
            'content' => 'Draft',
        ];
    }
}
