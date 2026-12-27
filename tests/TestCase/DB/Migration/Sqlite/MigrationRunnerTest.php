<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Migration\Sqlite;

use Fyre\DB\Exceptions\DbException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

use function array_column;

final class MigrationRunnerTest extends TestCase
{
    use SqliteConnectionTrait;

    public function testAddPluginNamespace(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Other');

        $this->assertArraysAreIdentical(
            [],
            $this->migrationRunner->getMigrations(plugin: 'Blog')
        );

        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');

        $this->assertArraysAreIdentical(
            ['Blog'],
            $this->migrationRunner->getPluginNames()
        );

        $this->assertCount(
            3,
            $this->migrationRunner->getMigrations(plugin: 'Blog')
        );
    }

    public function testAddPluginNamespaceCaseConflict(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Plugin name `blog` is already in use.');

        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');
        $this->migrationRunner->addPluginNamespace('blog', 'Tests\Mock\Other');
    }

    public function testAddPluginNamespaceInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid plugin name ``.');

        $this->migrationRunner->addPluginNamespace('', 'Tests\Mock\Migrations');
    }

    public function testClearPluginNamespaces(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');
        $this->migrationRunner->clear();

        $this->assertArraysAreIdentical(
            [],
            $this->migrationRunner->getPluginNames()
        );

        $this->assertArraysAreIdentical(
            [],
            $this->migrationRunner->getMigrations()
        );
    }

    public function testMissingPluginHistory(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('No migration namespace is registered for plugin `Missing`.');

        $this->migrationRunner->getHistory(plugin: 'Missing');
    }

    public function testRollbackRetainsMissingMigrationHistory(): void
    {
        $this->expectException(DbException::class);
        $this->expectExceptionMessageIs('Migration implementation `3_Test3` could not be found.');

        $this->migrationRunner->migrate();
        $this->migrationRunner->clearNamespaces();

        try {
            $this->migrationRunner->rollback(steps: 1);
        } finally {

            $this->assertArraysAreIdentical(
                ['3_Test3', '2_Test2', '1_Test1'],
                $this->migrationRunner->getHistory()->all() |> array_column(?, 'migration')
            );

            $this->schema->clear();

            $this->assertTrue(
                $this->schema->hasTable('test3')
            );
        }
    }
}
