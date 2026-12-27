<?php
declare(strict_types=1);

namespace Fyre\ORM;

use Countable;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\DB\ResultSet;
use Fyre\DB\Type;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\Utility\Collection;
use Fyre\Utility\EnumHelper;
use Generator;
use Iterator;
use IteratorAggregate;
use JsonSerializable;
use Override;
use Stringable;
use UnitEnum;

use function array_any;
use function array_merge;
use function array_reverse;
use function assert;
use function count;
use function explode;
use function in_array;

/**
 * Wraps database results and maps rows to ORM entities, supporting buffered or streaming iteration.
 *
 * Note: Iteration consumes the underlying {@see ResultSet} and will free it when complete.
 * When buffering is disabled, eager-loading can be performed incrementally while streaming
 * results.
 *
 * @phpstan-type ResultColumn array{
 *     field: string,
 *     properties: string[],
 *     matching: string|null,
 *     type: Type|null,
 *     enumClass: class-string<UnitEnum>|null
 * }
 *
 * @template TEntity of Entity = Entity
 *
 * @mixin Collection<int, TEntity>
 *
 * @implements IteratorAggregate<int, TEntity>
 */
class Result implements Countable, IteratorAggregate, JsonSerializable, Stringable
{
    use DebugTrait;
    use MacroTrait {
        __call as protected callMacro;
    }

    /**
     * @var array<string, array<string, mixed>>
     */
    protected array|null $aliasMap = null;

    /**
     * @var TEntity[]|null
     */
    protected array|null $buffer;

    protected int|null $chunkSize;

    /**
     * @var Collection<int, TEntity>
     */
    protected Collection $collection;

    /**
     * @var array<string, ResultColumn>
     */
    protected array $columnMap = [];

    protected bool $freed = false;

    /**
     * @var SelectQuery<TEntity>|null
     */
    protected SelectQuery|null $query;

    /**
     * @var ResultSet<TEntity>
     */
    protected ResultSet $result;

    /**
     * Constructs a Result.
     *
     * Note: Buffered results load relationships for all entities at once. Streaming
     * results load relationships for one chunk of entities at a time.
     *
     * @param ResultSet $result The ResultSet.
     * @param SelectQuery<TEntity> $query The SelectQuery.
     * @param bool $buffer Whether to buffer the results.
     */
    public function __construct(
        ResultSet $result,
        SelectQuery $query,
        bool $buffer = true
    ) {
        $eagerLoad = $query->getEagerLoadPaths() !== [];

        $this->buffer = $buffer ? [] : null;
        $this->chunkSize = $eagerLoad && !$buffer ? $query->getChunkSize() : null;
        $this->query = $query;
        $this->result = $result
            ->decorate(fn(array $row): Entity => $this->parseRow($row) |> $this->buildEntity(...));

        $this->collection = new Collection(function(): Generator {
            $index = 0;

            while (($entity = $this->buffer[$index] ?? $this->read()) !== null) {
                yield $entity;
                $index++;
            }
        });

        if ($eagerLoad && $buffer) {
            static::loadContain(
                $this->collection->toArray(),
                $query->getContain(),
                $query,
                $query->getAlias()
            );
        }
    }

    /**
     * Destroys the Result.
     */
    public function __destruct()
    {
        $this->free();
    }

    /**
     * Calls a Collection method.
     *
     * @param string $method The method.
     * @param array<mixed> $arguments Arguments to pass to the method.
     * @return mixed The return value.
     */
    public function __call(string $method, array $arguments): mixed
    {
        if (static::hasMacro($method)) {
            return $this->callMacro($method, $arguments);
        }

        return $this->collection->$method(...$arguments);
    }

    /**
     * Converts the collection to a JSON encoded string.
     *
     * @return string The JSON encoded string.
     */
    #[Override]
    public function __toString(): string
    {
        return (string) $this->collection;
    }

    /**
     * Returns the column count.
     *
     * @return int The column count.
     */
    public function columnCount(): int
    {
        return $this->result->columnCount();
    }

    /**
     * Returns the result columns.
     *
     * @return string[] The result columns.
     */
    public function columns(): array
    {
        return $this->result->columns();
    }

    /**
     * Returns the result count.
     *
     * @return int The result count.
     */
    #[Override]
    public function count(): int
    {
        return $this->result->count();
    }

    /**
     * Returns a result by index.
     *
     * Buffered results use a zero-based index. When streaming, the index is relative
     * to the next unread entity and fetching advances the cursor.
     *
     * @param int $index The index.
     * @return TEntity|null The result.
     */
    public function fetch(int $index): Entity|null
    {
        if ($this->buffer !== null && $index >= 0) {
            while (!$this->freed && count($this->buffer) <= $index) {
                $this->read();
            }

            return $this->buffer[$index] ?? null;
        }

        foreach ($this as $key => $entity) {
            if ($key === $index) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * Releases the underlying result and stops reading rows.
     *
     * Previously buffered entities remain available.
     */
    public function free(): void
    {
        if ($this->freed) {
            return;
        }

        $this->freed = true;
        $this->result->free();
        $this->result->clearBuffer();
        $this->query = null;
        $this->aliasMap = null;
        $this->columnMap = [];

        if ($this->buffer !== null) {
            $this->collection = new Collection($this->buffer);
        }
    }

    /**
     * Returns the collection Iterator.
     *
     * @return Iterator<int, TEntity> The collection Iterator.
     */
    #[Override]
    public function getIterator(): Iterator
    {
        return $this->collection->getIterator();
    }

    /**
     * Returns a Type class for a column.
     *
     * @param string $name The column name.
     * @return Type|null The Type.
     */
    public function getType(string $name): Type|null
    {
        return $this->result->getType($name);
    }

    /**
     * Converts the collection to an array for JSON serializing.
     *
     * @return mixed[] The array for serializing.
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->collection->jsonSerialize();
    }

    /**
     * Builds an entity from parsed data.
     *
     * @param array<string, mixed> $data The parsed data.
     * @return TEntity The Entity.
     */
    protected function buildEntity(array $data): Entity
    {
        $query = $this->getQuery();
        $matching = $query->getMatching();

        foreach ($matching as $name => $relationship) {
            $data['_matchingData'][$name] = $relationship->getTarget()
                ->hydrateEntity($data['_matchingData'][$name] ?? []);
        }

        /** @var TEntity $entity */
        $entity = $query->getModel()->hydrateEntity($data);

        return $entity;
    }

    /**
     * Returns the alias map.
     *
     * @return array<string, array<string, mixed>> The alias map.
     */
    protected function getAliasMap(): array
    {
        if ($this->aliasMap === null) {
            $query = $this->getQuery();

            $aliasMap = [
                $query->getAlias() => [
                    'model' => $query->getModel(),
                    'properties' => [],
                ],
            ];

            static::buildAliasMap($aliasMap, $query->getContain());

            // Hydrate nested joins before their parents.
            $this->aliasMap = array_reverse($aliasMap);
        }

        return $this->aliasMap;
    }

    /**
     * Returns the destination and type of a result column.
     *
     * @param string $name The full column name.
     * @return ResultColumn The column metadata.
     */
    protected function getColumn(string $name): array
    {
        if (isset($this->columnMap[$name])) {
            return $this->columnMap[$name];
        }

        $field = $name;
        $source = null;
        $matching = null;

        $parts = explode('__', $name, 2);

        if (isset($parts[1])) {
            [$alias, $property] = $parts;
            $source = $this->getAliasMap()[$alias] ?? null;

            $matches = $this->getQuery()->getMatching();

            if (isset($matches[$alias])) {
                $matching = $alias;
            }

            if ($source !== null || $matching !== null) {
                $field = $property;
            }
        }

        $schema = $source ? $source['model']->getSchema() : null;
        $matchingOnly = $matching !== null && $source === null;
        $type = null;
        $enumClass = null;

        if ($schema?->hasColumn($field)) {
            $column = $schema->column($field);
            $type = $column->type();
            $enumClass = $column->getEnumClass();
        } else if (!$matchingOnly) {
            $type = $this->getType($name);
        }

        $this->columnMap[$name] = [
            'field' => $field,
            'properties' => $source['properties'] ?? [],
            'matching' => $matching,
            'type' => $type,
            'enumClass' => $enumClass,
        ];

        return $this->columnMap[$name];
    }

    /**
     * Returns the query while the result is being read.
     *
     * @return SelectQuery<TEntity> The SelectQuery.
     */
    protected function getQuery(): SelectQuery
    {
        assert($this->query !== null);

        return $this->query;
    }

    /**
     * Loads relationships without advancing the result cursor.
     *
     * @param int $index The first row index.
     * @param int $size The maximum number of parents.
     */
    protected function loadChunk(int $index, int $size): void
    {
        $entities = [];

        for ($i = 0; $i < $size; $i++) {
            $entity = $this->result->fetch($index + $i);

            if ($entity === null) {
                break;
            }

            $entities[] = $entity;
        }

        $query = $this->getQuery();

        static::loadContain($entities, $query->getContain(), $query, $query->getAlias());
    }

    /**
     * Parses a result row.
     *
     * Note: Joined columns are expected to use the `Alias__column` naming convention.
     * Schema types are preferred when available, with result-set metadata used as a fallback.
     *
     * @param array<string, mixed> $row The row.
     * @return array<string, mixed> The parsed data.
     */
    protected function parseRow(array $row): array
    {
        $data = [];

        foreach ($row as $name => $value) {
            $column = $this->getColumn($name);
            $field = $column['field'];

            if ($column['matching'] !== null) {
                $data['_matchingData'][$column['matching']][$field] = $value;
            }

            if ($column['type'] === null) {
                continue;
            }

            $pointer = &$data;
            foreach ($column['properties'] as $property) {
                $pointer[$property] ??= [];
                $pointer = &$pointer[$property];
            }

            $value = $column['type']->fromDatabase($value);
            $enumClass = $column['enumClass'];

            $pointer[$field] = $enumClass ? EnumHelper::parseValue($enumClass, $value) : $value;
        }

        $aliasMap = $this->getAliasMap();

        foreach ($aliasMap as $alias) {
            if ($alias['properties'] === []) {
                continue;
            }

            $pointer = &$data;
            $pathExists = true;

            foreach ($alias['properties'] as $property) {
                if (!isset($pointer[$property])) {
                    $pathExists = false;
                    break;
                }

                $pointer = &$pointer[$property];
            }

            if (!$pathExists) {
                continue;
            }

            if (!array_any($pointer, static fn(mixed $value): bool => $value !== null && $value !== [])) {
                $pointer = null;
            } else {
                $pointer = $alias['model']->hydrateEntity($pointer);
            }
        }

        return $data;
    }

    /**
     * Reads the next entity from the result set.
     *
     * @return TEntity|null The next entity, or null if the result is exhausted.
     */
    protected function read(): Entity|null
    {
        if ($this->freed || !$this->result->valid()) {
            $this->free();

            return null;
        }

        $index = $this->result->key();

        if ($this->chunkSize !== null && $index % $this->chunkSize === 0) {
            $this->loadChunk($index, $this->chunkSize);
        }

        $entity = $this->result->current();

        $this->result->clearBuffer($index);
        $this->result->next();

        if ($this->buffer !== null) {
            $this->buffer[] = $entity;
        }

        if (!$this->result->valid()) {
            $this->free();
        }

        return $entity;
    }

    /**
     * Builds the alias map.
     *
     * @param array<string, array<string, mixed>> $aliasMap The alias map.
     * @param array<string, array<string, mixed>> $contain The contain relationships.
     * @param string[] $properties The properties.
     */
    protected static function buildAliasMap(array &$aliasMap, array $contain, array $properties = []): void
    {
        foreach ($contain as $name => $data) {
            $relationship = $data['relationship'];

            assert($relationship instanceof Relationship);

            $data['strategy'] ??= $relationship->getStrategy();

            if ($data['strategy'] !== 'join' || isset($aliasMap[$name])) {
                continue;
            }

            $property = $relationship->getProperty();

            $aliasMap[$name] = [
                'model' => $relationship->getTarget(),
                'properties' => array_merge($properties, [$property]),
            ];

            static::buildAliasMap($aliasMap, $data['contain'], $aliasMap[$name]['properties']);
        }
    }

    /**
     * Loads contain relationships for entities.
     *
     * @param Entity[] $entities The entities.
     * @param array<string, array<string, mixed>> $contain The contain relationships.
     * @param SelectQuery $query The Query.
     * @param string $pathPrefix The path prefix.
     */
    protected static function loadContain(
        array $entities,
        array $contain,
        SelectQuery $query,
        string $pathPrefix
    ): void {
        if ($entities === []) {
            return;
        }

        $eagerLoadPaths = $query->getEagerLoadPaths();

        foreach ($contain as $name => $data) {
            $path = $pathPrefix.'.'.$name;
            $relationship = $data['relationship'];
            unset($data['relationship']);

            assert($relationship instanceof Relationship);

            $data['strategy'] ??= $relationship->getStrategy();

            if ($data['strategy'] !== 'join' || in_array($path, $eagerLoadPaths, true)) {
                $data['connectionType'] ??= $query->getConnectionType();
                $relationship->loadRelated($entities, $query, ...$data);

                continue;
            }

            $property = $relationship->getProperty();

            $relations = [];
            foreach ($entities as $entity) {
                if (!$entity->hasValue($property)) {
                    continue;
                }

                $relations[] = $entity->get($property);
            }

            static::loadContain($relations, $data['contain'], $query, $path);
        }
    }
}
