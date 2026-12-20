<?php
declare(strict_types=1);

namespace Tests\Mock\Seeders;

use Fyre\DB\Seed\Seeder;
use Override;
use Tests\Mock\Factories\PostsFactory;
use Tests\Mock\Factories\UsersFactory;

class DemoSeeder extends Seeder
{
    public function __construct(
        protected UsersFactory $users,
        protected PostsFactory $posts
    ) {}

    #[Override]
    public function run(): void
    {
        $author = $this->users->create();

        $this->posts->published()->createMany(2, [
            'user_id' => $author->get('id'),
        ]);
    }
}
