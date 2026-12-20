<?php
declare(strict_types=1);

namespace Fyre\DB\Forge\Presets;

use Fyre\DB\Forge\Forge;
use Fyre\DB\Forge\Preset;
use Fyre\DB\Forge\Table;
use Fyre\DB\Types\IntegerType;
use Fyre\DB\Types\StringType;
use Override;

/**
 * Provides the database queue statistics table definition.
 *
 * @internal
 */
class QueueStatsPreset extends Preset
{
    #[Override]
    public const TABLE = 'fyre__queue_stats';

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected static function build(Forge $forge): Table
    {
        return $forge
            ->build(static::TABLE)
            ->clear()
            ->addColumn('queue_id', [
                'type' => StringType::class,
                'length' => 64,
            ])
            ->addColumn('queue', [
                'type' => StringType::class,
                'length' => 255,
            ])
            ->addColumn('completed', [
                'type' => IntegerType::class,
                'precision' => 20,
                'default' => 0,
            ])
            ->addColumn('failed', [
                'type' => IntegerType::class,
                'precision' => 20,
                'default' => 0,
            ])
            ->addColumn('total', [
                'type' => IntegerType::class,
                'precision' => 20,
                'default' => 0,
            ])
            ->setPrimaryKey('queue_id');
    }
}
