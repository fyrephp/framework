<?php
declare(strict_types=1);

namespace Fyre\DB\Forge\Presets;

use Fyre\DB\Forge\Forge;
use Fyre\DB\Forge\Preset;
use Fyre\DB\Forge\Table;
use Fyre\DB\Types\DateTimeType;
use Fyre\DB\Types\IntegerType;
use Fyre\DB\Types\StringType;
use Fyre\DB\Types\TextType;
use Override;

/**
 * Provides the database queue job table definition.
 *
 * @internal
 */
class QueueJobsPreset extends Preset
{
    #[Override]
    public const TABLE = 'fyre__queue_jobs';

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected static function build(Forge $forge): Table
    {
        return $forge
            ->build(static::TABLE)
            ->clear()
            ->addColumn('id', [
                'type' => IntegerType::class,
                'autoIncrement' => true,
            ])
            ->addColumn('queue_id', [
                'type' => StringType::class,
                'length' => 64,
            ])
            ->addColumn('job_id', [
                'type' => StringType::class,
                'length' => 32,
            ])
            ->addColumn('payload', [
                'type' => TextType::class,
                'length' => 16_777_215,
            ])
            ->addColumn('unique_hash', [
                'type' => StringType::class,
                'length' => 32,
                'nullable' => true,
            ])
            ->addColumn('reservation', [
                'type' => StringType::class,
                'length' => 32,
                'nullable' => true,
            ])
            ->addColumn('status', [
                'type' => StringType::class,
                'length' => 10,
            ])
            ->addColumn('available_at', [
                'type' => DateTimeType::class,
                // PostgreSQL can round an immediate job up to the next second.
                'fractionalSeconds' => 6,
                'nullable' => true,
            ])
            ->setPrimaryKey('id')
            ->addIndex('fyre__queue_jobs__available', [
                'columns' => ['queue_id', 'available_at', 'id'],
            ])
            ->addIndex('fyre__queue_jobs__unique', [
                'columns' => ['queue_id', 'unique_hash'],
                'unique' => true,
            ])
            ->addIndex('fyre__queue_jobs__job', [
                'columns' => 'job_id',
                'unique' => true,
            ]);
    }
}
