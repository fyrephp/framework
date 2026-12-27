<?php
declare(strict_types=1);

namespace Tests\TestCase\ORM\Shared;

use Fyre\DB\Exceptions\DbException;
use Fyre\DB\Seed\SeederRunner;
use Fyre\ORM\Exceptions\PersistenceFailedException;

trait SeederTestTrait
{
    public function testCreatesRelatedPostsOnEachRun(): void
    {
        $runner = $this->container->build(SeederRunner::class)
            ->addNamespace('Tests\Mock\Seeders');

        $this->container->instance(SeederRunner::class, $runner);

        $runner->run('Database');
        $runner->run('Demo');

        $users = $this->modelRegistry->use('Users')
            ->find()
            ->contain('Posts')
            ->all();

        $this->assertCount(
            2,
            $users
        );

        foreach ($users as $user) {

            $this->assertCount(
                2,
                $user->posts
            );

            $this->assertSame(
                'Published',
                $user->posts[0]->content
            );
        }
    }

    public function testStopsOnFailedAuthor(): void
    {
        $Users = $this->modelRegistry->use('Users');
        $Users->getRules()->add(static fn(): bool => false);

        $runner = $this->container->build(SeederRunner::class)
            ->addNamespace('Tests\Mock\Seeders');

        try {
            $runner->run('Demo');

            $this->fail('Expected the author save to fail.');
        } catch (DbException $exception) {

            $this->assertStringContainsString(
                'DemoSeeder',
                $exception->getMessage()
            );

            $this->assertInstanceOf(
                PersistenceFailedException::class,
                $exception->getPrevious()
            );
        }

        $this->assertSame(
            0,
            $this->modelRegistry->use('Posts')->find()->count()
        );
    }
}
