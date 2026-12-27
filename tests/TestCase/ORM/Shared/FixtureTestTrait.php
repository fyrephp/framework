<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fyre\ORM\Factory;
use Override;
use Tests\Mock\Factories\PostsFactory;
use Tests\Mock\Factories\UsersFactory;
use Tests\Mock\Fixtures\NotesFixture;
use Tests\Mock\Fixtures\UsersFixture;

trait FixtureTestTrait
{
    public function testControlsFactoryAssociations(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $comment = $this->getMockBuilder(Factory::class)
            ->setConstructorArgs([$this->modelRegistry])
            ->onlyMethods(['definition'])
            ->getMock();

        $comment->expects($this->never())->method('definition');

        $post = $posts->state([
            'comments' => [$comment],
        ]);

        $author = $users->state([
            'posts' => [$post],
        ]);

        $fixture = new UsersFixture($this->modelRegistry, $author, $posts);

        $fixture->run();

        $this->assertSame(
            ['users', 'posts'],
            $fixture->getTables()
        );

        $this->assertSame(
            2,
            $this->modelRegistry->use('Posts')->find()->count()
        );

        $this->assertSame(
            0,
            $this->modelRegistry->use('Comments')->find()->count()
        );
    }

    public function testMorphToFactory(): void
    {
        $fixture = $this->container->build(NotesFixture::class);

        $this->assertSame(
            ['notes', 'items', 'posts'],
            $fixture->getTables()
        );

        $fixture->run();

        $note = $fixture->getModel()
            ->find(contain: 'Subject')
            ->firstOrFail();

        $this->assertSame(
            'post',
            $note->get('subject_type')
        );

        $this->assertSame(
            'Example post',
            $note->get('subject')->get('title')
        );
    }

    public function testMorphToFixedType(): void
    {
        $posts = $this->container->build(PostsFactory::class);

        $fixture = new class ($this->modelRegistry, $posts) extends NotesFixture
        {
            #[Override]
            protected array|string|null $associated = [
                'Subject' => [
                    'type' => 'post',
                    'associated' => ['Comments.Users'],
                ],
            ];

            #[Override]
            protected string $classAlias = 'Notes';
        };

        $this->assertSame(
            ['notes', 'posts', 'comments', 'users'],
            $fixture->getTables()
        );
    }

    public function testMorphToTypeCallback(): void
    {
        $posts = $this->container->build(PostsFactory::class)
            ->state([
                'comments' => [['content' => 'First comment']],
            ]);

        $fixture = new class ($this->modelRegistry, $posts) extends NotesFixture
        {
            #[Override]
            protected string $classAlias = 'Notes';

            #[Override]
            public function associated(): array
            {
                return [
                    'Subject' => [
                        'type' => static fn(array $data): string => 'post',
                        'associated' => [['Comments' => ['Users']]],
                    ],
                ];
            }
        };

        $this->assertSame(
            ['notes', 'items', 'posts', 'comments', 'users'],
            $fixture->getTables()
        );

        $fixture->run();

        $this->assertSame(
            'post',
            $fixture->getModel()->find()->firstOrFail()->get('subject_type')
        );

        $this->assertSame(
            'First comment',
            $this->modelRegistry->use('Comments')->find()->firstOrFail()->get('content')
        );
    }

    public function testUsesFactoryData(): void
    {
        $fixture = $this->container->build(UsersFixture::class);
        $fixture->getModel()->getRules()->add(static fn(): bool => false);

        $fixture->run();

        [$first, $second] = $this->modelRegistry->use('Users')
            ->find()
            ->contain('Posts')
            ->orderBy(['id' => 'ASC'])
            ->all()
            ->toArray();

        $this->assertSame(
            'Ada',
            $first->name
        );

        $this->assertSame(
            'Grace',
            $second->name
        );

        $this->assertSame(
            'Published',
            $second->posts[0]->content
        );
    }
}
