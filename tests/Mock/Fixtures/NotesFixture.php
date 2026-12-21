<?php
declare(strict_types=1);

namespace Tests\Mock\Fixtures;

use Fyre\ORM\ModelRegistry;
use Fyre\TestSuite\Fixture\Fixture;
use Override;
use Tests\Mock\Factories\PostsFactory;

class NotesFixture extends Fixture
{
    #[Override]
    protected array|string|null $associated = 'Subject';

    public function __construct(
        ModelRegistry $modelRegistry,
        protected PostsFactory $posts
    ) {
        parent::__construct($modelRegistry);
    }

    #[Override]
    public function data(): iterable
    {
        return [
            ['subject' => $this->posts],
        ];
    }
}
