<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Seed;

use Fyre\Core\Container;
use Fyre\Core\Engine;
use Fyre\Core\Loader;
use Fyre\Core\Traits\DebugTrait;
use Fyre\DB\Exceptions\DbException;
use Fyre\DB\Seed\Seeder;
use Fyre\DB\Seed\SeederRunner;
use Fyre\ORM\ModelRegistry;
use Override;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Mock\Seeders\DemoSeeder;

use function class_uses;

final class SeederRunnerTest extends TestCase
{
    protected Engine $app;

    protected SeederRunner $seederRunner;

    public function testDebug(): void
    {
        $this->assertContains(
            DebugTrait::class,
            class_uses(SeederRunner::class)
        );

        $this->assertContains(
            DebugTrait::class,
            class_uses(Seeder::class)
        );
    }

    public function testGetNamespaces(): void
    {
        $this->assertArraysAreIdentical(
            [
                'App\Seeders\\',
                'Tests\Mock\Seeders\\',
            ],
            $this->seederRunner->getNamespaces()
        );
    }

    public function testRunBuildsFreshSeeder(): void
    {
        $first = $this->createMock(DemoSeeder::class);
        $first->expects($this->once())->method('run');

        $second = $this->createMock(DemoSeeder::class);
        $second->expects($this->once())->method('run');

        $container = $this->createMock(Container::class);
        $container->expects($this->exactly(2))
            ->method('build')
            ->with(DemoSeeder::class)
            ->willReturn($first, $second);

        $runner = new SeederRunner($container)
            ->addNamespace('Tests\Mock');

        $runner->run('Seeders.Demo');
        $runner->run('Seeders/Demo');
    }

    public function testRunMissingSeeder(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Seeder `Missing` does not exist.');

        $this->seederRunner->run('Missing');
    }

    public function testRunNestedFailureAndRetry(): void
    {
        $failure = new RuntimeException('Users unavailable.');

        $models = $this->createStub(ModelRegistry::class);
        $models->method('use')->willThrowException($failure);

        $this->app->instance(ModelRegistry::class, $models);

        // A failed run must leave both seeders available for retry.
        for ($i = 0; $i < 2; $i++) {
            try {
                $this->seederRunner->run('Database');

                $this->fail('Expected the nested seeder to fail.');
            } catch (DbException $e) {

                $this->assertStringContainsString(
                    'DatabaseSeeder` failed',
                    $e->getMessage()
                );

                $previous = $e->getPrevious();

                $this->assertInstanceOf(
                    DbException::class,
                    $previous
                );

                $this->assertStringContainsString(
                    'DemoSeeder` failed',
                    $previous->getMessage()
                );

                $this->assertSame(
                    $failure,
                    $previous->getPrevious()
                );
            }
        }
    }

    public function testRunRecursiveSeeder(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs(
            'Seeder `Tests\Mock\Seeders\RecursiveSeeder` failed: Seeder `Tests\Mock\Seeders\RecursiveSeeder` is already running.'
        );

        $this->seederRunner->run('Recursive');
    }

    #[Override]
    protected function setUp(): void
    {
        $this->app = new Engine(new Loader());

        $this->seederRunner = $this->app->use(SeederRunner::class)
            ->addNamespace('Tests\Mock\Seeders');
    }
}
