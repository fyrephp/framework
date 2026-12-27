<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fiber;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Exceptions\PersistenceFailedException;
use Fyre\ORM\Factory;
use Fyre\ORM\RuleSet;
use InvalidArgumentException;
use Override;
use Tests\Mock\Entities\Post;
use Tests\Mock\Factories\NotesFactory;
use Tests\Mock\Factories\PostsFactory;
use Tests\Mock\Factories\UsersFactory;

trait FactoryTestTrait
{
    public function testCreateManyRollsBackFailedBatch(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        $factory->getModel()->getRules()->add(RuleSet::isUnique(['title']));

        try {
            $factory->createMany(2, [
                'title' => 'Duplicate',
            ]);

            $this->fail('Expected a rule failure.');
        } catch (PersistenceFailedException $exception) {

            $this->assertSame(
                'Duplicate',
                $exception->getEntity()->get('title')
            );
        }

        $this->assertSame(
            0,
            $factory->getModel()->find()->count()
        );
    }

    public function testCreateManyZeroCount(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        $this->assertSame(
            [],
            $factory->createMany(0)
        );
    }

    public function testCreateNestedAssociations(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $post = $posts->published()->state([
            'comments' => [
                ['content' => 'First comment'],
            ],
        ]);

        $user = $users->create([
            'posts' => [$post],
        ]);

        $this->assertSame(
            $user->id,
            $user->posts[0]->user_id
        );

        $this->assertSame(
            $user->posts[0]->id,
            $user->posts[0]->comments[0]->post_id
        );

        $this->assertSame(
            1,
            $this->modelRegistry->use('Comments')->find()->count()
        );
    }

    public function testCreateRelatedEntities(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $post = $posts->create([
            'user' => $users,
        ]);

        $this->assertFalse(
            $post->isNew()
        );

        $this->assertNotNull(
            $post->get('user_id')
        );

        $this->assertSame(
            $post->user->id,
            $post->get('user_id')
        );

        $this->assertSame(
            1,
            $posts->getModel()->find()->count()
        );

        $this->assertSame(
            1,
            $users->getModel()->find()->count()
        );
    }

    public function testCreateValidates(): void
    {
        $this->expectException(PersistenceFailedException::class);
        $this->expectExceptionMessageIs('Failed to save entity for model `Posts`.');

        $factory = $this->container->build(PostsFactory::class);

        $factory->create([
            'title' => '',
        ]);
    }

    public function testDataAllowsRepeatedFactories(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $post = $this->container->build(PostsFactory::class)->published();

        $data = $users->data([
            'posts' => [$post, $post],
        ]);

        $this->assertArraysAreIdentical(
            [$post->data(), $post->data()],
            $data['posts']
        );
    }

    public function testDataPreservesPlainAssociationsAlongsideFactories(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $data = $users->data([
            'address' => ['city' => 'London'],
            'posts' => [$posts],
        ]);

        $this->assertArraysAreIdentical(
            [
                'name' => 'Ada',
                'address' => ['city' => 'London'],
                'posts' => [$posts->data()],
            ],
            $data
        );
    }

    public function testDataRejectsCircularFactoriesAndAllowsRetry(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $post = $posts->state([
            'comments' => [$users],
        ]);

        try {
            $users->data([
                'posts' => [$post],
            ]);

            $this->fail('Expected a circular factory definition.');
        } catch (OrmException $e) {

            $this->assertSame(
                'Circular factory definition for `Tests\Mock\Factories\UsersFactory`.',
                $e->getMessage()
            );
        }

        $this->assertSame(
            'Ada',
            $users->data()['name']
        );
    }

    public function testDataResolvesIndependentlyInFibers(): void
    {
        $factory = new class ($this->modelRegistry) extends PostsFactory
        {
            #[Override]
            protected function definition(): array
            {
                if (Fiber::getCurrent()) {
                    Fiber::suspend();
                }

                return parent::definition();
            }
        };

        $fiber = new Fiber($factory->data(...));
        $fiber->start();

        $data = $factory->data();

        $fiber->resume();

        $this->assertArraysAreIdentical(
            $data,
            $fiber->getReturn()
        );
    }

    public function testDataStopsRecursiveDefinitionsWithFreshInstances(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('Factory nesting exceeds the maximum depth of 64.');

        $factory = new class ($this->modelRegistry) extends PostsFactory
        {
            #[Override]
            protected function definition(): array
            {
                return new self($this->modelRegistry)->data();
            }
        };

        $factory->data();
    }

    public function testMakeIgnoresExcludedFactories(): void
    {
        $users = $this->container->build(UsersFactory::class);

        $excluded = $this->getMockBuilder(Factory::class)
            ->setConstructorArgs([$this->modelRegistry])
            ->onlyMethods(['definition'])
            ->getMock();

        $excluded->expects($this->never())->method('definition');

        $user = $users->make([
            'address' => $excluded,
            'posts' => [
                [
                    'title' => 'First post',
                    'user' => $excluded,
                ],
            ],
        ]);

        $this->assertNull(
            $user->get('address')
        );

        $this->assertNull(
            $user->posts[0]->get('user')
        );
    }

    public function testMakeLeavesUnusedRelationshipsUnloaded(): void
    {
        $posts = $this->container->build(PostsFactory::class);
        $posts->getModel()->belongsTo('Editors', ['classAlias' => 'Users']);

        $posts->make();

        $this->assertFalse(
            $this->modelRegistry->isLoaded('Editors')
        );
    }

    public function testMakeMany(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        [$first, $second] = $factory->makeMany(2, [
            'title' => 'Shared title',
        ]);

        $this->assertNotSame(
            $first,
            $second
        );

        $this->assertSame(
            'Shared title',
            $first->get('title')
        );

        $this->assertSame(
            'Shared title',
            $second->get('title')
        );

        $this->assertSame(
            0,
            $factory->getModel()->find()->count()
        );
    }

    public function testMakeManyNegativeCount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The entity count cannot be negative.');

        $factory = $this->container->build(PostsFactory::class);

        $factory->makeMany(-1);
    }

    public function testMakeNestedAssociations(): void
    {
        $users = $this->container->build(UsersFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $post = $posts->state([
            'comments' => [
                ['content' => ''],
            ],
        ]);

        $user = $users->make([
            'posts' => [$post],
            'address' => ['suburb' => 'Brisbane'],
        ]);

        $this->assertNull(
            $user->get('address')
        );

        $this->assertTrue(
            $user->posts[0]->comments[0]->hasErrors()
        );

        $this->assertSame(
            0,
            $this->modelRegistry->use('Comments')->find()->count()
        );
    }

    public function testMakeRelatedEntities(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        $post = $factory->make([
            'user' => [
                'name' => 'Ada',
            ],
        ]);

        $this->assertInstanceOf(
            Post::class,
            $post
        );

        $this->assertTrue(
            $post->isNew()
        );

        $this->assertTrue(
            $post->user->isNew()
        );

        $this->assertSame(
            0,
            $factory->getModel()->find()->count()
        );

        $this->assertSame(
            0,
            $this->modelRegistry->use('Users')->find()->count()
        );
    }

    public function testMakeValidates(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        $post = $factory->make([
            'title' => '',
        ]);

        $this->assertTrue(
            $post->hasErrors()
        );
    }

    public function testMorphFactoryCallback(): void
    {
        $notes = new class ($this->modelRegistry) extends NotesFactory
        {
            #[Override]
            protected string $classAlias = 'Notes';

            #[Override]
            public function associated(): array
            {
                return [
                    'Subject' => [
                        'type' => static fn(array $data): string => isset($data['subject']['title']) ? 'post' : 'item',
                    ],
                ];
            }
        };

        $posts = $this->container->build(PostsFactory::class);

        $fromArray = $notes->make([
            'subject' => $posts->data(),
        ]);

        $fromFactory = $notes->make([
            'subject' => $posts,
        ]);

        $this->assertInstanceOf(
            Post::class,
            $fromArray->get('subject')
        );

        $this->assertInstanceOf(
            Post::class,
            $fromFactory->get('subject')
        );

        $this->assertSame(
            'post',
            $fromFactory->get('subject_type')
        );
    }

    public function testMorphFactoryConflictingType(): void
    {
        $this->expectException(OrmException::class);
        $this->expectExceptionMessageIs('The factory does not match the selected morph type.');

        $notes = $this->container->build(NotesFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $notes->make([
            'subject' => $posts,
            'subject_type' => 'item',
        ]);
    }

    public function testMorphFactoryData(): void
    {
        $notes = $this->container->build(NotesFactory::class);
        $posts = $this->container->build(PostsFactory::class);

        $this->assertArraysAreIdentical(
            [
                'subject' => $posts->data(),
                'subject_type' => 'post',
            ],
            $notes->data(['subject' => $posts])
        );
    }

    public function testMorphFactoryMixedParents(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Notes = $this->modelRegistry->use('Notes');

        $Users->hasMany('Notes', ['foreignKey' => 'tenant_id']);

        $Notes->removeRelationship('Subject')
            ->morphTo('Subject', [
                'types' => [
                    'post' => 'Posts',
                    'user' => 'Users',
                ],
            ]);

        $posts = $this->container->build(PostsFactory::class);
        $users = $this->container->build(UsersFactory::class);

        $author = $users->withNotes()->make([
            'notes' => [
                ['subject' => $posts],
                ['subject' => $users],
            ],
        ]);

        $notes = $author->get('notes');

        $this->assertSame(
            'Posts',
            $notes[0]->get('subject')->getModelAlias()
        );

        $this->assertSame(
            'Users',
            $notes[1]->get('subject')->getModelAlias()
        );
    }

    public function testMorphFactoryNestedParents(): void
    {
        $Posts = $this->modelRegistry->use('Posts');
        $Posts->morphTo('Owner', ['types' => ['user' => 'Users']]);

        $notes = $this->container->build(NotesFactory::class);
        $posts = $this->container->build(PostsFactory::class);
        $users = $this->container->build(UsersFactory::class);

        $note = $notes->withOwner()->make([
            'subject' => $posts->state(['owner' => $users]),
        ]);

        $post = $note->get('subject');

        $this->assertSame(
            'post',
            $note->get('subject_type')
        );

        $this->assertSame(
            'user',
            $post->get('owner_type')
        );

        $this->assertSame(
            'Ada',
            $post->get('owner')->get('name')
        );
    }

    public function testState(): void
    {
        $factory = $this->container->build(PostsFactory::class);

        $published = $factory->published()->state([
            'title' => '  Edited  ',
        ]);

        $this->assertSame(
            'Draft',
            $factory->data()['content']
        );

        $this->assertSame(
            'Published',
            $published->data()['content']
        );

        $this->assertSame(
            'Edited',
            $published->make()->get('title')
        );
    }

    public function testStateOverrides(): void
    {
        $published = $this->container->build(PostsFactory::class)->published();

        $post = $published->make([
            'content' => 'Custom',
        ]);

        $this->assertSame(
            'Custom',
            $post->get('content')
        );

        $this->assertSame(
            'Published',
            $published->make()->get('content')
        );
    }
}
