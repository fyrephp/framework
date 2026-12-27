<?php
declare(strict_types=1);

namespace Fyre\DB\Handlers\Sqlite;

use Fyre\DB\Expressions\FunctionExpression;
use Fyre\DB\Expressions\ValueExpressionInterface;
use Fyre\DB\Queries\SelectQuery;
use Fyre\DB\QueryGenerator;
use Fyre\DB\ValueBinder;
use InvalidArgumentException;
use Override;

use function array_chunk;
use function array_map;
use function count;
use function implode;
use function sprintf;
use function strtolower;

/**
 * Compiles SQLite SQL for query builders.
 */
class SqliteQueryGenerator extends QueryGenerator
{
    protected const CONDITION_GROUP_SIZE = 128;

    protected const UNION_TERM_LIMIT = 500;

    // Smaller statements reduce SQLite's preparation and binding costs.
    #[Override]
    protected const WRITE_PARAMETER_LIMIT = 256;

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function buildComparison(
        ValueExpressionInterface $field,
        string $operator,
        mixed $value,
        ValueBinder|null $binder = null
    ): string {
        $operator = match ($operator) {
            'IS DISTINCT FROM' => 'IS NOT',
            'IS NOT DISTINCT FROM' => 'IS',
            default => $operator,
        };

        return parent::buildComparison($field, $operator, $value, $binder);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function buildFunction(FunctionExpression $function, ValueBinder|null $binder = null): string
    {
        $name = $function->getName();
        $arguments = $function->getArguments();

        switch ($name) {
            case 'CONCAT':
                return array_map($this->parseExpression(?, $binder), $arguments)
                    |> implode(' || ', ?);
            case 'DATE_ADD':
            case 'DATE_SUB':
                [$expression, $value, $unit] = $arguments;
                $expression = $this->parseExpression($expression, $binder);
                $value = $this->parseExpression($value, $binder);
                $unit = strtolower((string) $unit);

                if ($unit === 'week') {
                    $value = '('.$value.' * 7)';
                    $unit = 'day';
                }

                if ($name === 'DATE_SUB') {
                    $value = '-'.$value;
                }

                return 'DATETIME('.$expression.', '.$value.' || '.$this->connection->quote(' '.$unit).')';
            case 'DATE_DIFF':
                [$start, $end] = $arguments;
                $start = $this->parseExpression($start, $binder);
                $end = $this->parseExpression($end, $binder);

                return '(JULIANDAY('.$start.') - JULIANDAY('.$end.'))';
            case 'DATE_PART':
            case 'EXTRACT':
                [$part, $expression] = $arguments;
                $part = strtolower((string) $part);
                $format = match ($part) {
                    'day' => '%d',
                    'dayofyear' => '%j',
                    'hour' => '%H',
                    'minute' => '%M',
                    'month' => '%m',
                    'second' => '%S',
                    'week' => '%W',
                    'year' => '%Y',
                    default => throw new InvalidArgumentException(sprintf(
                        'SQLite date part `%s` is not supported.',
                        $part
                    )),
                };
                $expression = $this->parseExpression($expression, $binder);

                return 'CAST(STRFTIME('.$this->connection->quote($format).', '.$expression.') AS INTEGER)';
            case 'DAY_OF_WEEK':
                [$expression] = $arguments;
                $expression = $this->parseExpression($expression, $binder);

                return '(CAST(STRFTIME(\'%w\', '.$expression.') AS INTEGER) + 1)';
            case 'JSON_VALUE':
                [$expression, $path] = $arguments;
                $expression = $this->parseExpression($expression, $binder);
                $path = $this->parseExpression($path, $binder);

                return 'JSON_EXTRACT('.$expression.', '.$path.')';
            case 'NOW':
                [$type] = $arguments;

                return match (strtolower((string) $type)) {
                    'date' => 'CURRENT_DATE',
                    'time' => 'CURRENT_TIME',
                    default => 'CURRENT_TIMESTAMP',
                };
            case 'WEEK_DAY':
                [$expression] = $arguments;
                $expression = $this->parseExpression($expression, $binder);

                return '((CAST(STRFTIME(\'%w\', '.$expression.') AS INTEGER) + 6) % 7)';
        }

        return parent::buildFunction($function, $binder);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function buildOnConflict(array $conflictKeys, array $values, array $excludeUpdateKeys): string
    {
        $quotedKeys = array_map(
            $this->connection->quoteIdentifierPart(...),
            $conflictKeys
        );

        $query = ' ON CONFLICT';
        $query .= ' ('.implode(', ', $quotedKeys).')';
        $query .= ' DO UPDATE SET ';

        $query .= static::getUpsertColumns($conflictKeys, $values, $excludeUpdateKeys)
            |> array_map(function(int|string $column): string {
                $column = $this->connection->quoteIdentifierPart((string) $column);

                return $column.' = excluded.'.$column;
            }, ?)
            |> implode(', ', ?);

        return $query;
    }

    /**
     * Keeps each compound SELECT within SQLite's term limit.
     */
    #[Override]
    protected function buildUnion(string $sql, array $unions, ValueBinder|null $binder = null): string
    {
        if (count($unions) < self::UNION_TERM_LIMIT) {
            return parent::buildUnion($sql, $unions, $binder);
        }

        // Each group starts with the result of the preceding SELECT.
        $groups = array_chunk($unions, self::UNION_TERM_LIMIT - 1);

        foreach ($groups as $i => $group) {
            if ($i > 0) {
                $sql = 'SELECT * FROM ('.$sql.')';
            }

            $sql = parent::buildUnion($sql, $group, $binder);
        }

        return $sql;
    }

    /**
     * SQLite only supports parentheses around a branch when it is a subquery.
     */
    #[Override]
    protected function wrapUnionQuery(string $sql, SelectQuery|null $query = null): string
    {
        if (!$query) {
            return $sql;
        }

        if (
            $query->getWith() !== [] ||
            $query->getUnion() !== [] ||
            $query->getOrderBy() !== [] ||
            $query->getLimit() !== null ||
            $query->getOffset() !== 0 ||
            $query->getGroupLimit() !== null
        ) {
            return 'SELECT * FROM ('.$sql.')';
        }

        return $sql;
    }

    /**
     * Groups long chains of AND or OR to stay below SQLite's expression depth limit.
     */
    #[Override]
    protected static function buildConditionGroup(array $groups, string $type): string|null
    {
        while (count($groups) > static::CONDITION_GROUP_SIZE) {
            $groups = array_chunk($groups, static::CONDITION_GROUP_SIZE)
                |> array_map(
                    static fn(array $chunk): array => [(string) parent::buildConditionGroup($chunk, $type)],
                    ?
                );
        }

        return parent::buildConditionGroup($groups, $type);
    }
}
