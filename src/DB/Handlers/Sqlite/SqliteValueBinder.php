<?php
declare(strict_types=1);

namespace Fyre\DB\Handlers\Sqlite;

use Fyre\DB\ValueBinder;
use Override;

/**
 * Uses SQLite's numbered placeholders to bind values by position.
 *
 * @internal
 */
class SqliteValueBinder extends ValueBinder
{
    /**
     * {@inheritDoc}
     */
    #[Override]
    public function bind(mixed $value): string
    {
        $position = $this->count() + 1;
        $this->bindings[$position] = $value;

        return '?'.$position;
    }
}
