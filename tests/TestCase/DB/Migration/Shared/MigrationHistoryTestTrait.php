<?php
declare(strict_types=1);

namespace Tests\TestCase\DB\Migration\Shared;

use Fyre\DB\Types\DateTimeType;
use Fyre\DB\Types\IntegerType;
use Fyre\DB\Types\StringType;
use Fyre\Utility\DateTime\DateTime;

use function array_column;

trait MigrationHistoryTestTrait
{
    public function testAllAfterMigration(): void
    {
        $this->migrationRunner->migrate();

        $history = $this->migrationRunner->getHistory()->all();

        $this->assertArraysAreIdentical(
            [
                '3_Test3',
                '2_Test2',
                '1_Test1',
            ],
            array_column($history, 'migration')
        );
    }

    public function testAllAfterRollback(): void
    {
        $this->migrationRunner->migrate();
        $this->migrationRunner->rollback(steps: 1);
        $this->migrationRunner->migrate();

        $history = $this->migrationRunner->getHistory()->all();

        $this->assertArraysAreIdentical(
            [
                '3_Test3',
                '2_Test2',
                '1_Test1',
            ],
            array_column($history, 'migration')
        );

        $this->assertArraysAreIdentical(
            [
                2,
                1,
                1,
            ],
            array_column($history, 'batch')
        );
    }

    public function testAllWithoutTable(): void
    {
        $this->assertArraysAreIdentical(
            [],
            $this->migrationRunner->getHistory()->all()
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );
    }

    public function testCheckTable(): void
    {
        $this->migrationRunner->getHistory()->checkTable();

        $this->schema->clear();

        $this->assertTrue(
            $this->schema->hasTable('fyre__migrations')
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__locks')
        );
    }

    public function testGetNextBatchWithoutTable(): void
    {
        $this->assertSame(
            1,
            $this->migrationRunner->getHistory()->getNextBatch()
        );

        $this->assertFalse(
            $this->schema->hasTable('fyre__migrations')
        );
    }

    public function testPluginHistory(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');

        $application = $this->migrationRunner->getHistory();
        $blog = $this->migrationRunner->getHistory(plugin: 'Blog');

        $this->assertSame(
            $application,
            $this->migrationRunner->getHistory()
        );

        $this->assertSame(
            $blog,
            $this->migrationRunner->getHistory(plugin: 'Blog')
        );
    }

    public function testPluginMigrate(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');
        $this->migrationRunner->getHistory()->add('1_Test1', 5);

        $this->assertCount(
            2,
            $this->migrationRunner->getPendingMigrations()
        );

        $this->assertCount(
            3,
            $this->migrationRunner->getPendingMigrations(plugin: 'Blog')
        );

        $this->migrationRunner->migrate(plugin: 'Blog');

        $this->assertSame(
            3,
            $this->migrationRunner->getLastMigrationCount()
        );

        $this->assertSame(
            6,
            $this->migrationRunner->getHistory()->getNextBatch()
        );

        $this->assertSame(
            2,
            $this->migrationRunner->getHistory(plugin: 'Blog')->getNextBatch()
        );
    }

    public function testPluginRollback(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');
        $this->migrationRunner->getHistory()->add('1_Test1', 5);
        $this->migrationRunner->migrate(plugin: 'Blog');

        $this->assertCount(
            1,
            $this->migrationRunner->getRollbackMigrations()
        );

        $this->assertCount(
            3,
            $this->migrationRunner->getRollbackMigrations(plugin: 'Blog')
        );

        $this->migrationRunner->rollback(plugin: 'Blog');

        $this->assertArraysAreIdentical(
            [],
            $this->migrationRunner->getHistory(plugin: 'Blog')->all()
        );

        $this->assertArraysAreIdentical(
            ['1_Test1'],
            $this->migrationRunner->getHistory()->all() |> array_column(?, 'migration')
        );
    }

    public function testSchema(): void
    {
        $this->migrationRunner->getHistory()->add('Test', 1);

        $this->assertArraysAreIdentical(
            [],
            $this->forgeRegistry->use($this->db)
                ->build('fyre__migrations')
                ->clear()
                ->addColumn('id', [
                    'type' => IntegerType::class,
                    'autoIncrement' => true,
                ])
                ->addColumn('batch', [
                    'type' => IntegerType::class,
                ])
                ->addColumn('migration', [
                    'type' => StringType::class,
                ])
                ->addColumn('plugin', [
                    'type' => StringType::class,
                    'default' => '',
                ])
                ->addColumn('timestamp', [
                    'type' => DateTimeType::class,
                    'default' => 'CURRENT_TIMESTAMP',
                ])
                ->setPrimaryKey('id')
                ->addIndex('fyre__migrations__batch', [
                    'columns' => 'batch',
                ])
                ->addIndex('fyre__migrations__migration', [
                    'columns' => ['plugin', 'migration'],
                    'unique' => true,
                ])
                ->sql()
        );
    }

    public function testTimestamp(): void
    {
        $now = DateTime::now();

        $this->migrationRunner->migrate();

        $history = $this->migrationRunner->getHistory()->all();

        $this->assertGreaterThanOrEqual(
            $now,
            $this->typeParser->use('datetime')->parse($history[0]['timestamp'])
        );
    }

    public function testUpgradeHistory(): void
    {
        $this->migrationRunner->addPluginNamespace('Blog', 'Tests\Mock\Migrations');

        $this->forgeRegistry->use($this->db)
            ->build('fyre__migrations')
            ->clear()
            ->addColumn('id', [
                'type' => IntegerType::class,
                'autoIncrement' => true,
            ])
            ->addColumn('batch', [
                'type' => IntegerType::class,
            ])
            ->addColumn('migration', [
                'type' => StringType::class,
            ])
            ->addColumn('timestamp', [
                'type' => DateTimeType::class,
                'default' => 'CURRENT_TIMESTAMP',
            ])
            ->setPrimaryKey('id')
            ->addIndex('fyre__migrations__batch', [
                'columns' => 'batch',
            ])
            ->addIndex('fyre__migrations__migration', [
                'columns' => 'migration',
                'unique' => true,
            ])
            ->execute();

        $this->db->insert()
            ->into('fyre__migrations')
            ->values([
                [
                    'migration' => '1_Test1',
                    'batch' => 4,
                ],
            ])
            ->execute();

        $this->assertFalse(
            $this->schema->table('fyre__migrations')->hasColumn('plugin')
        );

        $history = $this->migrationRunner->getHistory();
        $history->checkTable();

        $this->assertTrue(
            $this->schema->table('fyre__migrations')->hasColumn('plugin')
        );

        $this->db->insert()
            ->into('fyre__migrations')
            ->values([
                [
                    'plugin' => 'Blog',
                    'migration' => '1_Test1',
                    'batch' => 1,
                ],
            ])
            ->execute();

        $rows = $history->all();

        $this->assertCount(1, $rows);
        $this->assertSame('', $rows[0]['plugin']);
        $this->assertSame('1_Test1', $rows[0]['migration']);
        $this->assertSame(4, $rows[0]['batch']);

        $this->assertSame(
            5,
            $history->getNextBatch()
        );

        $history->delete('1_Test1');

        $this->assertArraysAreIdentical(
            [],
            $history->all()
        );

        $this->assertArraysAreIdentical(
            ['1_Test1'],
            $this->migrationRunner->getHistory(plugin: 'Blog')->all() |> array_column(?, 'migration')
        );
    }
}
