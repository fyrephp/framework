<?php
declare(strict_types=1);

namespace Fyre\ORM\Rules;

use Closure;
use Fyre\DB\Connection;
use Fyre\DB\Queries\SelectQuery;
use Fyre\DB\QueryGenerator;
use Fyre\DB\ValueBinder;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Queries\SelectQuery as OrmSelectQuery;
use InvalidArgumentException;

use function array_chunk;
use function array_column;
use function array_first;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function intdiv;
use function max;
use function min;

/**
 * Matches rule inputs by position using the target columns' comparison rules.
 *
 * @internal
 */
class CandidateQuery
{
    // SQLite limits a compound SELECT to 500 terms, including the empty first term.
    protected const UNION_TERM_LIMIT = 500;

    /**
     * @var array<string, string>
     */
    protected array $columns = [];

    protected Connection $connection;

    /**
     * @param string[] $fields The target columns.
     * @return positive-int The number of inputs that fit in one query.
     */
    public static function maxRows(array $fields): int
    {
        $width = count($fields) |> max(1, ?);
        $rows = intdiv(Model::KEY_PARAMETER_LIMIT, $width) |> max(1, ?);

        return min($rows, self::UNION_TERM_LIMIT - 1);
    }

    /**
     * Constructs a CandidateQuery.
     *
     * @param Model $model The target model.
     * @param string[] $fields The target columns.
     * @param string $connectionType The connection type.
     */
    public function __construct(
        protected Model $model,
        array $fields,
        protected string $connectionType = Model::READ
    ) {
        $this->connection = $model->getConnection($connectionType);

        $fields = array_values($fields);

        foreach ($fields as $i => $field) {
            $this->columns['key'.$i] = $model->aliasField($field);
        }
    }

    /**
     * Finds values that match a stored row or an earlier input in this group.
     *
     * @param array<int, array<string, mixed>> $values The input rows.
     * @return array<int, true> The conflicting positions.
     */
    public function conflicts(array $values): array
    {
        if ($values === []) {
            return [];
        }

        // All candidates must be visible to the same window function.
        return $this->execute($values, includeDuplicates: true);
    }

    /**
     * Checks one input against stored rows, optionally excluding the row being updated.
     *
     * @param array<string, mixed> $values The input values.
     * @param (Closure(OrmSelectQuery): OrmSelectQuery)|null $callback The query callback.
     * @param Entity|null $exclude The entity being updated.
     */
    public function exists(array $values, Closure|null $callback = null, Entity|null $exclude = null): bool
    {
        $conditions = QueryGenerator::combineConditions($this->columns, $values);

        if ($exclude) {
            $primaryKeys = $this->model->getPrimaryKey();
            $fields = array_map($this->model->aliasField(...), $primaryKeys);
            $primaryValues = $exclude->extract($primaryKeys);

            QueryGenerator::combineConditions($fields, $primaryValues) |> $conditions->not(...);
        }

        $query = $this->targetQuery()->where($conditions);

        if ($callback) {
            $query = $callback($query);
        }

        return $query->count() > 0;
    }

    /**
     * Finds references that match stored rows.
     *
     * @param array<int, array<string, mixed>> $values The input rows.
     * @return array<int, true> The matching positions.
     */
    public function matches(array $values): array
    {
        $batches = static::maxRows($this->columns) |> array_chunk($values, ?, true);
        $matched = [];

        foreach ($batches as $batch) {
            $matched += $this->execute($batch, includeDuplicates: false);
        }

        return $matched;
    }

    /**
     * Builds a derived table of bound input values and their positions.
     *
     * @param array<int, array<string, mixed>> $values The input rows.
     */
    protected function candidates(array $values, ValueBinder $binder): SelectQuery
    {
        // The empty first SELECT supplies the target types and collations.
        $query = $this->connection
            ->select([
                'position' => 0,
                ...$this->columns,
            ])
            ->from([
                $this->model->getAlias() => $this->model->getTable(),
            ])
            ->where('1 = 0');

        foreach ($values as $i => $row) {
            $fields = [$i];

            foreach ($row as $value) {
                $fields[] = $binder->bind($value) |> $query->literal(...);
            }

            $this->connection->select($fields) |> $query->unionAll(...);
        }

        return $query;
    }

    /**
     * Returns the positions of inputs that matched the rule query.
     *
     * @param non-empty-array<int, array<string, mixed>> $values The input rows.
     * @param bool $includeDuplicates Whether to include duplicates within the group.
     * @return array<int, true> The matching positions.
     */
    protected function execute(array $values, bool $includeDuplicates): array
    {
        if (count($values) === 1) {
            $position = array_key_first($values);

            if (!$this->exists($values[$position])) {
                return [];
            }

            return [$position => true];
        }

        $binder = new ValueBinder();
        $candidates = $this->candidates($values, $binder);

        $query = $this->connection->select('candidates.position');
        $matches = $this->storedRows($values) |> $query->expr('OR')->exists(...);

        if ($includeDuplicates) {
            $candidates = $this->rankedCandidates($candidates);
            $matches->gt('candidates.occurrence', $query->literal('1'));
        }

        $rows = $query
            ->from([
                'candidates' => $candidates,
            ])
            ->where($matches)
            ->execute($binder);

        $matched = [];

        foreach ($rows as $row) {
            $matched[$row['position']] = true;
        }

        return $matched;
    }

    /**
     * Numbers equal inputs in their original order.
     */
    protected function rankedCandidates(SelectQuery $candidates): SelectQuery
    {
        $columns = array_keys($this->columns);

        $occurrence = $candidates->func()
            ->rowNumber()
            ->partitionBy($columns)
            ->orderBy([
                'position' => 'ASC',
            ]);

        return $this->connection
            ->select([
                'position',
                ...$columns,
                'occurrence' => $occurrence,
            ])
            ->from([
                'inputs' => $candidates,
            ]);
    }

    /**
     * Matches a stored row against every column of the current candidate.
     *
     * @param non-empty-array<int, array<string, mixed>> $values The input rows.
     */
    protected function storedRows(array $values): OrmSelectQuery
    {
        $sourceFields = array_first($values) |> array_keys(...);

        if (count($sourceFields) !== count($this->columns)) {
            throw new InvalidArgumentException('Condition fields and values must contain the same number of elements.');
        }

        $query = $this->targetQuery();
        $conditions = $query->expr();
        $columns = array_keys($this->columns);

        foreach ($sourceFields as $i => $sourceField) {
            $column = $columns[$i];
            $field = $this->columns[$column];
            $candidate = 'candidates.'.$column;
            $hasNull = array_column($values, $sourceField) |> in_array(null, ?, true);

            if ($hasNull) {
                $query->identifier($candidate) |> $conditions->isNotDistinctFrom($field, ?);
            } else {
                $conditions->equalFields($field, $candidate);
            }
        }

        return $query->where($conditions);
    }

    /**
     * Builds the target query for both individual and grouped checks.
     */
    protected function targetQuery(): OrmSelectQuery
    {
        return $this->model->find(
            fields: array_values($this->columns),
            connectionType: $this->connectionType,
            events: false
        );
    }
}
