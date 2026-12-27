<?php
declare(strict_types=1);

namespace Tests\TestCase\Commands;

use Fyre\Console\Command;
use Fyre\Console\CommandRunner;
use Fyre\Core\Config;
use Fyre\Core\Engine;
use Fyre\Core\Loader;
use Fyre\DB\Migration\MigrationRunner;
use Fyre\DB\Schema\Schema;
use Fyre\DB\Schema\SchemaRegistry;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Mock\Forum\ForumPlugin;
use Tests\Mock\Plugin\BlogPlugin;

use function rewind;
use function stream_get_contents;
use function substr_count;

use const PHP_EOL;

final class DbPluginMigrationCommandTest extends TestCase
{
    use ConsoleTestTrait;

    protected CommandRunner $commandRunner;

    protected MigrationRunner $migrationRunner;

    protected Schema $schema;

    public function testDbMigrate(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->run('db:migrate')
        );

        $this->assertTrue(
            $this->schema->hasTable('test1')
        );

        $this->assertFalse(
            $this->schema->hasTable('posts')
        );

        $this->assertFalse(
            $this->schema->hasTable('forum_posts')
        );
    }

    public function testDbMigrateAll(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:migrate', '--all'])
        );

        $this->assertTrue(
            $this->schema->hasTable('test1')
        );

        $this->assertTrue(
            $this->schema->hasTable('posts')
        );

        $this->assertTrue(
            $this->schema->hasTable('forum_posts')
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;34mApplication\033[0m".PHP_EOL.
            "\033[0;32mApplied 3 migration(s).\033[0m".PHP_EOL.
            "\033[0;34mPlugin Blog\033[0m".PHP_EOL.
            "\033[0;32mApplied 1 migration(s).\033[0m".PHP_EOL.
            "\033[0;34mPlugin Forum\033[0m".PHP_EOL.
            "\033[0;32mApplied 1 migration(s).\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );
    }

    public function testDbMigrateAllDryRun(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:migrate', '--all', '--dry-run'])
        );

        rewind($this->output);

        $output = stream_get_contents($this->output);

        $this->assertIsString($output);

        $this->assertSame(
            2,
            substr_count($output, '1_CreatePosts')
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__locks')
        );
    }

    public function testDbMigrateConflictingOptions(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->handle(['fyre', 'db:migrate', '--plugin=Blog', '--all'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mThe --plugin and --all options cannot be used together.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );
    }

    public function testDbMigrateMissingPluginName(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->handle(['fyre', 'db:migrate', '--plugin'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mInvalid value for --plugin: true\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );
    }

    public function testDbMigratePlugin(): void
    {
        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:migrate', '--plugin=Blog'])
        );

        $this->assertTrue(
            $this->schema->hasTable('posts')
        );

        $this->assertFalse(
            $this->schema->hasTable('test1')
        );

        $this->assertFalse(
            $this->schema->hasTable('forum_posts')
        );

        $this->assertSame(
            1,
            $this->migrationRunner->getHistory()->getNextBatch()
        );

        $this->assertSame(
            2,
            $this->migrationRunner->getHistory(plugin: 'Blog')->getNextBatch()
        );

        $this->assertSame(
            1,
            $this->migrationRunner->getHistory(plugin: 'Forum')->getNextBatch()
        );
    }

    public function testDbRollbackAll(): void
    {
        $this->migrationRunner->migrate();
        $this->migrationRunner->migrate(plugin: 'Blog');
        $this->migrationRunner->migrate(plugin: 'Forum');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:rollback', '--all'])
        );

        $this->assertFalse(
            $this->schema->hasTable('test1')
        );

        $this->assertFalse(
            $this->schema->hasTable('posts')
        );

        $this->assertFalse(
            $this->schema->hasTable('forum_posts')
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;34mPlugin Forum\033[0m".PHP_EOL.
            "\033[0;32mRolled back 1 migration(s).\033[0m".PHP_EOL.
            "\033[0;34mPlugin Blog\033[0m".PHP_EOL.
            "\033[0;32mRolled back 1 migration(s).\033[0m".PHP_EOL.
            "\033[0;34mApplication\033[0m".PHP_EOL.
            "\033[0;32mRolled back 3 migration(s).\033[0m".PHP_EOL,
            stream_get_contents($this->output)
        );
    }

    public function testDbRollbackPlugin(): void
    {
        $this->migrationRunner->migrate(plugin: 'Blog');
        $this->migrationRunner->migrate(plugin: 'Forum');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:rollback', '--plugin=Blog'])
        );

        $this->assertFalse(
            $this->schema->hasTable('posts')
        );

        $this->assertTrue(
            $this->schema->hasTable('forum_posts')
        );

        $this->assertSame(
            'down',
            $this->migrationRunner->getStatus(plugin: 'Blog')[0]['status']
        );

        $this->assertSame(
            'up',
            $this->migrationRunner->getStatus(plugin: 'Forum')[0]['status']
        );
    }

    public function testDbRollbackPluginDryRun(): void
    {
        $this->migrationRunner->migrate(plugin: 'Blog');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:rollback', '--plugin=Blog', '--dry-run'])
        );

        rewind($this->output);

        $this->assertSame(
            '+---------------+--------+'.PHP_EOL.
            '| Migration     | Action |'.PHP_EOL.
            '+---------------+--------+'.PHP_EOL.
            '| 1_CreatePosts | down   |'.PHP_EOL.
            '+---------------+--------+'.PHP_EOL,
            stream_get_contents($this->output)
        );

        $this->assertTrue(
            $this->schema->hasTable('posts')
        );

        $this->assertSame(
            'up',
            $this->migrationRunner->getStatus(plugin: 'Blog')[0]['status']
        );
    }

    public function testDbRollbackUnknownPlugin(): void
    {
        $this->assertSame(
            Command::CODE_ERROR,
            $this->commandRunner->handle(['fyre', 'db:rollback', '--plugin=Missing'])
        );

        rewind($this->error);

        $this->assertSame(
            "\033[0;31mNo migration namespace is registered for plugin `Missing`.\033[0m".PHP_EOL,
            stream_get_contents($this->error)
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );
    }

    public function testDbStatusAll(): void
    {
        $this->migrationRunner->migrate(plugin: 'Blog');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:status', '--all'])
        );

        rewind($this->output);

        $this->assertSame(
            "\033[0;34mApplication\033[0m".PHP_EOL.
            '+-----------+--------+-------+'.PHP_EOL.
            '| Migration | Status | Batch |'.PHP_EOL.
            '+-----------+--------+-------+'.PHP_EOL.
            '| 1_Test1   | down   | -     |'.PHP_EOL.
            '| 2_Test2   | down   | -     |'.PHP_EOL.
            '| 3_Test3   | down   | -     |'.PHP_EOL.
            '+-----------+--------+-------+'.PHP_EOL.
            "\033[0;34mPlugin Blog\033[0m".PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL.
            '| Migration     | Status | Batch |'.PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL.
            '| 1_CreatePosts | up     | 1     |'.PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL.
            "\033[0;34mPlugin Forum\033[0m".PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL.
            '| Migration     | Status | Batch |'.PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL.
            '| 1_CreatePosts | down   | -     |'.PHP_EOL.
            '+---------------+--------+-------+'.PHP_EOL,
            stream_get_contents($this->output)
        );
    }

    public function testDbStatusPluginConnection(): void
    {
        $this->migrationRunner->migrate(plugin: 'Blog');

        $default = $this->migrationRunner->getHistory(plugin: 'Blog');

        $this->assertSame(
            Command::CODE_SUCCESS,
            $this->commandRunner->handle(['fyre', 'db:status', '--plugin=Blog', '--db=other'])
        );

        $other = $this->migrationRunner->getHistory(plugin: 'Blog');

        $this->assertNotSame($default, $other);

        $this->assertArraysAreIdentical(
            [],
            $other->all()
        );

        $this->assertCount(
            1,
            $default->all()
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $loader = new Loader()
            ->addNamespaces([
                'Fyre' => 'src',
                'Tests' => 'tests',
            ]);

        $app = new Engine($loader);

        $app->use(Config::class)
            ->load('app');

        $this->setUpConsole($app);

        $app->addPlugin(BlogPlugin::class)
            ->addPlugin(ForumPlugin::class);

        $this->commandRunner = $app->use(CommandRunner::class);
        $this->migrationRunner = $app->use(MigrationRunner::class)
            ->addNamespace('Tests\Mock\Migrations');

        $this->schema = $app->use(SchemaRegistry::class)
            ->use($this->migrationRunner->getConnection());
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->migrationRunner->getConnection()->disconnect();
    }
}
