<?php
declare(strict_types=1);

namespace Tests\Mock\Fixtures;

use Fyre\ORM\ModelRegistry;
use Fyre\TestSuite\Fixture\Fixture;
use Override;
use Tests\Mock\Factories\PostsFactory;
use Tests\Mock\Factories\UsersFactory;

class UsersFixture extends Fixture
{
    #[Override]
    protected array|string|null $associated = 'Posts';

    public function __construct(
        ModelRegistry $modelRegistry,
        protected UsersFactory $users,
        protected PostsFactory $posts
    ) {
        parent::__construct($modelRegistry);
    }

    #[Override]
    public function data(): iterable
    {
        return [
            $this->users,
            [
                'name' => 'Grace',
                'posts' => [$this->posts->published()],
            ],
        ];
    }
}
