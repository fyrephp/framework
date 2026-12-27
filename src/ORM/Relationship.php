<?php
declare(strict_types=1);

namespace Fyre\ORM;

use Closure;
use Fyre\Core\Traits\DebugTrait;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\QueryGenerator;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\Utility\Collection;
use Fyre\Utility\Inflector;
use InvalidArgumentException;
use ReflectionMethod;
use Traversable;

use function array_all;
use function array_combine;
use function array_filter;
use function array_first;
use function array_is_list;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function sprintf;

/**
 * Provides a base relationship definition between models.
 *
 * Note: Relationships infer foreign/binding keys from model metadata when not explicitly
 * configured, and support multiple loading strategies (`select`, `subquery`, `cte`).
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 *
 * @mixin TTarget
 */
abstract class Relationship
{
    use DebugTrait;

    protected int|null $batchSize = null;

    /**
     * @var string|string[]
     */
    protected array|string $bindingKey;

    protected string $classAlias;

    /**
     * @var array<mixed>|Closure|ConditionExpression|string|null
     */
    protected array|Closure|ConditionExpression|string|null $conditions = null;

    protected bool $dependent = false;

    /**
     * @var string|string[]
     */
    protected array|string $foreignKey;

    protected string $joinType = 'LEFT';

    protected string $propertyName;

    /**
     * @var TSource
     */
    protected Model $source;

    protected string $strategy = 'select';

    /**
     * @var TTarget
     */
    protected Model $target;

    /**
     * @var string[]
     */
    protected array $validStrategies = ['select', 'subquery', 'cte'];

    /**
     * Constructs a Relationship.
     *
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     * @param Inflector $inflector The Inflector.
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     */
    public function __construct(
        protected ModelRegistry $modelRegistry,
        protected Inflector $inflector,
        protected string $name,
        array $options = []
    ) {
        $defaults = [
            'source',
            'classAlias',
            'propertyName',
            'joinType',
            'conditions',
            'dependent',
        ];

        $options['classAlias'] ??= $this->name;

        foreach ($defaults as $property) {
            if (!isset($options[$property])) {
                continue;
            }

            $this->$property = $options[$property];
        }

        if (isset($options['batchSize'])) {
            $this->setBatchSize($options['batchSize']);
        }

        if (isset($options['foreignKey'])) {
            $this->setForeignKey($options['foreignKey']);
        }

        if (isset($options['bindingKey'])) {
            $this->setBindingKey($options['bindingKey']);
        }

        if (isset($options['strategy'])) {
            $this->setStrategy($options['strategy']);
        }
    }

    /**
     * Calls a method on the target model.
     *
     * @param string $method The method name.
     * @param array<mixed> $arguments The method arguments.
     * @return mixed The result.
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->getTarget()->$method(...$arguments);
    }

    /**
     * Returns a Relationship from the target model.
     *
     * @param string $name The property name.
     * @return Relationship The Relationship instance.
     */
    public function __get(string $name): Relationship
    {
        return $this->getTarget()->$name;
    }

    /**
     * Checks whether a Relationship exists on the target model.
     *
     * @param string $name The relationship name.
     * @return bool Whether the Relationship exists.
     */
    public function __isset(string $name): bool
    {
        return $this->getTarget()->hasRelationship($name);
    }

    /**
     * Builds join data.
     *
     * Note: Join conditions are derived from the owning side/binding key configuration and
     * merged with relationship and user-provided conditions.
     *
     * @param array<string, mixed> $options The join options.
     * @return array<string, array<string, mixed>> The join data.
     */
    public function buildJoins(array $options = []): array
    {
        $source = $this->getSource();
        $target = $this->getTarget();

        $options['alias'] ??= $target->getAlias();
        $options['sourceAlias'] ??= $source->getAlias();
        $options['type'] ??= $this->joinType;
        $options['conditions'] ??= null;

        $joinCondition = $this->buildJoinCondition($options['sourceAlias'], $options['alias']);

        $conditions = static::reduceConditions(
            $joinCondition,
            $this->getTargetConstraints($options['alias']),
            $this->conditions,
            $options['conditions']
        );

        if ($conditions === null) {
            $conditions = [];
        } else if (!is_array($conditions)) {
            $conditions = [$conditions];
        }

        return [
            $options['alias'] => [
                'table' => $target->getTable(),
                'type' => $options['type'],
                'conditions' => $conditions,
            ],
        ];
    }

    /**
     * Finds related data for entities.
     *
     * @param iterable<template-type<TSource, Model, 'TEntity'>> $entities The entities.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return Collection<int, template-type<TTarget, Model, 'TEntity'>> The related entities.
     */
    public function findRelated(
        array|Traversable $entities,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = Model::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): Collection {
        $sourceValues = $this->getRelatedKeyValues($entities);

        if ($sourceValues === []) {
            return Collection::empty();
        }

        $callback = $options['callback'] ?? null;
        unset($options['callback']);

        $query = $this->getTarget()
            ->find(
                $fields,
                $contain,
                $join,
                static::reduceConditions($conditions, $this->conditions),
                $orderBy ?? (isset($this->sort) ? $this->sort : null),
                $groupBy,
                $having,
                $limit,
                $offset,
                $epilog,
                $connectionType,
                $alias,
                $autoFields,
                ...$options
            );

        $this->findRelatedConditions($query, $sourceValues);

        if ($callback) {
            $query = $callback($query);
        }

        $this->applyTargetConstraints($query);

        if (
            $this->hasMultiple() &&
            count($sourceValues) > 1 &&
            $query->getLimit() !== null
        ) {
            $this->applyGroupLimit($query);
        }

        $result = $query->getResult();

        return new Collection($result->toList());
    }

    /**
     * Returns the batch size for related writes.
     *
     * @return int|null The batch size, or null for ordered writes.
     */
    public function getBatchSize(): int|null
    {
        return $this->batchSize;
    }

    /**
     * Returns the binding key.
     *
     * @return string|string[] The binding key.
     */
    public function getBindingKey(): array|string
    {
        if (isset($this->bindingKey)) {
            return $this->bindingKey;
        }

        $model = $this->isOwningSide() ? $this->getSource() : $this->getTarget();
        $primaryKeys = $model->getPrimaryKey();

        return is_array($this->getForeignKey()) ? $primaryKeys : ($primaryKeys[0] ?? '');
    }

    /**
     * Returns the conditions.
     *
     * @return array<mixed>|Closure|ConditionExpression|string|null The conditions.
     */
    public function getConditions(): array|Closure|ConditionExpression|string|null
    {
        return $this->conditions;
    }

    /**
     * Returns the foreign key.
     *
     * @return string|string[] The foreign key.
     */
    public function getForeignKey(): array|string
    {
        return $this->foreignKey ??= $this->source->getClassAlias()
            |> $this->modelKey(...);
    }

    /**
     * Returns the join type.
     *
     * @return string The join type.
     */
    public function getJoinType(): string
    {
        return $this->joinType;
    }

    /**
     * Returns the relationship name.
     *
     * @return string The relationship name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the relationship property name.
     *
     * @return string The relationship property name.
     */
    public function getProperty(): string
    {
        return $this->propertyName ??= $this->propertyName($this->name, $this->hasMultiple());
    }

    /**
     * Returns the source Model.
     *
     * @return TSource The Model instance for the source.
     */
    public function getSource(): Model
    {
        return $this->source;
    }

    /**
     * Returns the select strategy.
     *
     * @return string The strategy.
     */
    public function getStrategy(): string
    {
        return $this->strategy;
    }

    /**
     * Returns the target Model.
     *
     * @return TTarget The Model instance for the target.
     */
    public function getTarget(): Model
    {
        if (!isset($this->target)) {
            /** @var TTarget $target */
            $target = $this->modelRegistry->use($this->name, $this->classAlias);
            $this->target = $target;
        }

        return $this->target;
    }

    /**
     * Checks whether the relationship has multiple related items.
     *
     * @return bool Whether the relationship has multiple related items.
     */
    public function hasMultiple(): bool
    {
        return true;
    }

    /**
     * Checks whether the target is dependent.
     *
     * @return bool Whether the target is dependent.
     */
    public function isDependent(): bool
    {
        return $this->dependent;
    }

    /**
     * Checks whether the source is the owning side of the relationship.
     *
     * @return bool Whether the source is the owning side of the relationship.
     */
    public function isOwningSide(): bool
    {
        return true;
    }

    /**
     * Loads related data for entities.
     *
     * Note: Related entities are loaded in bulk and then assigned onto each entity. The
     * relationship property is marked clean (`dirty=false`) after assignment.
     *
     * @param iterable<template-type<TSource, Model, 'TEntity'>> $entities The entities.
     * @param SelectQuery<template-type<TTarget, Model, 'TEntity'>>|null $query The SelectQuery.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string|null $strategy The select strategy.
     * @param (Closure(SelectQuery<template-type<TTarget, Model, 'TEntity'>>): SelectQuery<template-type<TTarget, Model, 'TEntity'>>)|null $callback The contain callback.
     * @param string $connectionType The connection type.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     */
    public function loadRelated(
        array|Traversable $entities,
        SelectQuery|null $query = null,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string|null $strategy = null,
        Closure|null $callback = null,
        string $connectionType = Model::READ,
        bool|null $autoFields = null,
        mixed ...$options
    ): void {
        $sourceValues = $this->getRelatedKeyValues($entities);
        $property = $this->getProperty();
        $hasMultiple = $this->hasMultiple();

        if ($sourceValues === []) {
            foreach ($entities as $entity) {
                if (!$hasMultiple) {
                    $entity->set($property, null);
                } else {
                    $entity->set($property, []);
                }

                $entity->setDirty($property, false);
            }

            return;
        }

        $strategy ??= $this->getStrategy();
        $target = $this->getTarget();

        [$sourceKeys, $targetKeys] = $this->getMatchingKeys();

        if ($fields || !($autoFields ?? true)) {
            $fields = [
                ...(array) $fields,
                ...array_map($target->aliasField(...), $targetKeys),
            ];
        }

        if ($query) {
            $options = array_merge($query->getOptions(), $options);

            unset($options['connectionType']);
        }

        $newQuery = $target->find(
            $fields,
            $contain,
            $join,
            static::reduceConditions($conditions, $this->conditions),
            $orderBy ?? (isset($this->sort) ? $this->sort : null),
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $target->getAlias(),
            $autoFields,
            ...$options
        );

        if ($query && in_array($strategy, ['cte', 'subquery'], true)) {
            $this->findRelatedSubquery($newQuery, $query, $strategy === 'cte');
        } else {
            $this->findRelatedConditions($newQuery, $sourceValues);
        }

        if ($callback) {
            $newQuery = $callback($newQuery);
        }

        $this->applyTargetConstraints($newQuery);

        if (
            $hasMultiple &&
            count($sourceValues) > 1 &&
            $newQuery->getLimit() !== null
        ) {
            $this->applyGroupLimit($newQuery);
        }

        $groups = [];
        $children = $newQuery->toArray();

        foreach ($children as $child) {
            if ($child === null) {
                continue;
            }

            $key = $child->extract($targetKeys) |> Model::indexKey(...);
            $groups[$key][] = $child;
        }

        foreach ($entities as $entity) {
            $key = $entity->extract($sourceKeys) |> Model::indexKey(...);
            $matches = $groups[$key] ?? [];

            $entity->set($property, $hasMultiple ? $matches : array_first($matches));
            $entity->setDirty($property, false);
        }
    }

    /**
     * Saves related data for an entity.
     *
     * @param Entity $entity The entity.
     * @param bool $saveRelated Whether to save related entities.
     * @param bool $checkRules Whether to check model RuleSet.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param mixed ...$options The save options.
     *
     * @phpstan-param template-type<TSource, Model, 'TEntity'> $entity The entity.
     *
     * @return bool Whether the save was successful.
     */
    abstract public function saveRelated(
        Entity $entity,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        mixed ...$options
    ): bool;

    /**
     * Sets the batch size for independent related writes.
     *
     * @param int|null $batchSize The maximum number of related entities per batch.
     * @return static The Relationship instance.
     *
     * @throws InvalidArgumentException If the batch size is less than one.
     */
    public function setBatchSize(int|null $batchSize): static
    {
        if ($batchSize !== null && $batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be greater than zero.');
        }

        $this->batchSize = $batchSize;

        return $this;
    }

    /**
     * Sets the binding key.
     *
     * @param string|string[] $bindingKey The binding key.
     * @return static The Relationship.
     *
     * @throws InvalidArgumentException If the key is not a non-empty list of distinct columns.
     */
    public function setBindingKey(array|string $bindingKey): static
    {
        static::validateKey($bindingKey);

        $this->bindingKey = $bindingKey;

        return $this;
    }

    /**
     * Sets the conditions.
     *
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The conditions.
     * @return static The Relationship.
     */
    public function setConditions(array|Closure|ConditionExpression|string|null $conditions): static
    {
        $this->conditions = $conditions;

        return $this;
    }

    /**
     * Sets whether the target is dependent.
     *
     * @param bool $dependent Whether the target is dependent.
     * @return static The Relationship.
     */
    public function setDependent(bool $dependent): static
    {
        $this->dependent = $dependent;

        return $this;
    }

    /**
     * Sets the foreign key.
     *
     * @param string|string[] $foreignKey The foreign key.
     * @return static The Relationship.
     *
     * @throws InvalidArgumentException If the key is not a non-empty list of distinct columns.
     */
    public function setForeignKey(array|string $foreignKey): static
    {
        static::validateKey($foreignKey);

        $this->foreignKey = $foreignKey;

        return $this;
    }

    /**
     * Sets the join type.
     *
     * @param string $joinType The join type.
     * @return static The Relationship.
     */
    public function setJoinType(string $joinType): static
    {
        $this->joinType = $joinType;

        return $this;
    }

    /**
     * Sets the property name.
     *
     * @param string $propertyName The property name.
     * @return static The Relationship instance.
     */
    public function setProperty(string $propertyName): static
    {
        $this->propertyName = $propertyName;

        return $this;
    }

    /**
     * Sets the source Model.
     *
     * @param TSource $source The Model representing the source.
     * @return static The Relationship instance.
     */
    public function setSource(Model $source): static
    {
        $this->source = $source;

        return $this;
    }

    /**
     * Sets the select strategy.
     *
     * @param string $strategy The select strategy.
     * @return static The Relationship instance.
     *
     * @throws InvalidArgumentException If the strategy is not valid.
     */
    public function setStrategy(string $strategy): static
    {
        if (!in_array($strategy, $this->validStrategies, true)) {
            throw new InvalidArgumentException(sprintf(
                'Relationship strategy `%s` is not valid.',
                $strategy
            ));
        }

        $this->strategy = $strategy;

        return $this;
    }

    /**
     * Sets the target Model.
     *
     * @param TTarget $target The Model representing the target.
     * @return static The Relationship instance.
     */
    public function setTarget(Model $target): static
    {
        $this->target = $target;

        return $this;
    }

    /**
     * Removes related data from entities.
     *
     * @param iterable<template-type<TSource, Model, 'TEntity'>> $entities The entities.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param mixed ...$options The delete options.
     * @return bool Whether the unlink was successful.
     */
    public function unlinkAll(
        array|Traversable $entities,
        bool $cascade = true,
        bool $events = true,
        array|Closure|ConditionExpression|string|null $conditions = null,
        mixed ...$options
    ): bool {
        $relationship = $this->getUnlinkRelationship();

        if ($relationship !== $this) {
            return $relationship->unlinkAll($entities, $cascade, $events, $conditions, ...$options);
        }

        $relations = $this->findRelated($entities, ...$options, conditions: $conditions);

        return $relations->isEmpty() || $this->unlinkRelated($relations, $cascade, $events, ...$options);
    }

    /**
     * Unlinks children in parent order using a single lookup.
     *
     * @internal
     *
     * @template TEntity of Entity
     *
     * @param non-empty-array<int, TEntity> $entities The parent entities.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return TEntity|null The first failed parent, or null on success.
     */
    public function unlinkBatch(array $entities, bool $cascade = true, bool $events = true, mixed ...$options): Entity|null
    {
        if (new ReflectionMethod($this, 'unlinkAll')->class !== self::class) {
            if (!$this->unlinkAll($entities, $cascade, $events, ...$options)) {
                return array_first($entities);
            }

            return null;
        }

        $relationship = $this->getUnlinkRelationship();

        if ($relationship !== $this) {
            return $relationship->unlinkBatch($entities, $cascade, $events, ...$options);
        }

        $relations = $this->findRelated($entities, ...$options);

        if ($relations->isEmpty()) {
            return null;
        }

        [$bindingKeys, $foreignKeys] = $this->getKeyColumns();
        $parents = [];
        $children = [];

        foreach ($entities as $i => $entity) {
            $index = $entity->extract($bindingKeys) |> Model::indexKey(...);
            $parents[$index] ??= $i;
        }

        foreach ($relations as $relation) {
            $index = $relation->extract($foreignKeys) |> Model::indexKey(...);

            if (!isset($parents[$index])) {
                throw new OrmException(sprintf(
                    'Failed to match a related entity for relationship `%s`.',
                    $this->name
                ));
            }

            $children[$parents[$index]][] = $relation;
        }

        foreach ($entities as $i => $entity) {
            if (isset($children[$i]) && !$this->unlinkRelated($children[$i], $cascade, $events, ...$options)) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * Returns the aliased target fields used to match related entities.
     *
     * @param string $alias The table alias.
     * @return string[] The target fields.
     */
    protected function aliasTargetFields(string $alias): array
    {
        [, $targetKeys] = $this->getMatchingKeys();

        return array_map($this->getTarget()->aliasField(?, $alias), $targetKeys);
    }

    /**
     * Applies the limit and offset separately to each parent.
     *
     * @param SelectQuery<template-type<TTarget, Model, 'TEntity'>> $query The related query.
     */
    protected function applyGroupLimit(SelectQuery $query): void
    {
        $fields = $query->getAlias() |> $this->aliasTargetFields(...);

        $query
            ->groupLimit($query->getLimit(), $fields, $query->getOffset())
            ->limit(null, 0);
    }

    /**
     * Applies mandatory target constraints after any user callback.
     *
     * @param SelectQuery $query The related query.
     */
    protected function applyTargetConstraints(SelectQuery $query): void
    {
        $conditions = $query->getAlias() |> $this->getTargetConstraints(...);

        if ($conditions) {
            $query->where($conditions);
        }
    }

    /**
     * Builds the equality conditions for each pair of key columns.
     *
     * @param string $sourceAlias The source alias.
     * @param string $targetAlias The target alias.
     * @return ConditionExpression The join conditions.
     */
    protected function buildJoinCondition(string $sourceAlias, string $targetAlias): ConditionExpression
    {
        [$sourceKeys, $targetKeys] = $this->getMatchingKeys();
        $source = $this->getSource();
        $target = $this->getTarget();

        $conditions = new ConditionExpression();

        foreach ($sourceKeys as $i => $sourceKey) {
            $conditions->equalFields(
                $target->aliasField($targetKeys[$i], $targetAlias),
                $source->aliasField($sourceKey, $sourceAlias)
            );
        }

        return $conditions;
    }

    /**
     * Attaches the find related conditions to a query.
     *
     * @param SelectQuery<template-type<TTarget, Model, 'TEntity'>> $newQuery The new SelectQuery.
     * @param array<array<mixed>> $sourceValues The source values.
     */
    protected function findRelatedConditions(SelectQuery $newQuery, array $sourceValues): void
    {
        $targetFields = $newQuery->getAlias() |> $this->aliasTargetFields(...);
        $conditions = QueryGenerator::normalizeConditions($targetFields, $sourceValues);

        assert($conditions !== null);

        $newQuery->where($conditions);
    }

    /**
     * Attaches the find related subquery to a query.
     *
     * @param SelectQuery<template-type<TTarget, Model, 'TEntity'>> $newQuery The new SelectQuery.
     * @param SelectQuery<template-type<TTarget, Model, 'TEntity'>> $query The SelectQuery.
     * @param bool $cte Whether to use CTE strategy.
     */
    protected function findRelatedSubquery(SelectQuery $newQuery, SelectQuery $query, bool $cte = false): void
    {
        [$sourceKeys] = $this->getMatchingKeys();
        $alias = $query->getAlias();
        $query = clone $query;

        $fields = $groupBy = array_map($this->source->aliasField(?, $alias), $sourceKeys);
        $orderBy = $query->getOrderBy();
        $limit = $query->getLimit();
        $offset = $query->getOffset();

        if (!$limit && $orderBy === []) {
            $limit = null;
            $offset = 0;
        } else {
            $columns = $query->getSelect();
            foreach ($orderBy as $key => $value) {
                if (is_numeric($key) || !isset($columns[$key])) {
                    continue;
                }

                $fields[$key] = $columns[$key];
            }
        }

        // disable auto alias
        Closure::bind(function(): void {
            /** @var SelectQuery $this */
            $this->autoAlias = false;
        }, $query, SelectQuery::class)();

        $query
            ->select($fields, true)
            ->contain([], true)
            ->groupBy($groupBy, true)
            ->orderBy($orderBy, true)
            ->having([], true)
            ->limit($limit)
            ->offset($offset)
            ->forUpdate(enabled: false)
            ->epilog();

        $sourceAlias = $cte ? 'Target__'.$alias : $alias;

        if ($cte) {
            $newQuery->with([$sourceAlias => $query]);
        }

        $newQuery->join([
            [
                'table' => $cte ? $sourceAlias : $query,
                'alias' => $sourceAlias,
                'type' => 'INNER',
                'conditions' => $this->buildJoinCondition($sourceAlias, $newQuery->getAlias()),
            ],
        ]);
    }

    /**
     * Returns foreign key values in binding key order.
     *
     * @param Entity $parent The entity providing the binding values.
     * @return array<string, mixed> The values indexed by foreign key column.
     */
    protected function getForeignKeyValues(Entity $parent): array
    {
        [$bindingKeys, $foreignKeys] = $this->getKeyColumns();

        return array_combine($foreignKeys, $parent->extract($bindingKeys));
    }

    /**
     * Returns the binding and foreign key columns in matching order.
     *
     * @return array{string[], string[]} The binding and foreign key columns.
     *
     * @throws InvalidArgumentException If the keys have different lengths.
     */
    protected function getKeyColumns(): array
    {
        $bindingKeys = (array) $this->getBindingKey();
        $foreignKeys = (array) $this->getForeignKey();

        if (count($bindingKeys) !== count($foreignKeys)) {
            throw new InvalidArgumentException('Relationship binding and foreign keys must have the same number of columns.');
        }

        return [$bindingKeys, $foreignKeys];
    }

    /**
     * Returns the columns used to match source rows to target rows.
     *
     * @return array{string[], string[]} The source and target columns.
     */
    protected function getMatchingKeys(): array
    {
        [$bindingKeys, $foreignKeys] = $this->getKeyColumns();

        return $this->isOwningSide() ?
            [$bindingKeys, $foreignKeys] :
            [$foreignKeys, $bindingKeys];
    }

    /**
     * Returns the fields to clear when unlinking related rows.
     *
     * @return string[] The nullable fields.
     */
    protected function getNullableFields(): array
    {
        $model = $this->isOwningSide() ? $this->getTarget() : $this->getSource();
        $schema = $model->getSchema();

        return array_filter(
            (array) $this->getForeignKey(),
            static fn(string $field): bool => $schema->column($field)->isNullable()
        );
    }

    /**
     * Returns the related key values.
     *
     * @param iterable<template-type<TSource, Model, 'TEntity'>> $entities The entities.
     * @return array<array<string, mixed>> The related key values.
     */
    protected function getRelatedKeyValues(array|Traversable $entities): array
    {
        [$sourceKeys] = $this->getMatchingKeys();
        $sourceValues = [];

        foreach ($entities as $entity) {
            if (!array_all($sourceKeys, $entity->hasValue(...))) {
                continue;
            }

            $values = $entity->extract($sourceKeys);
            $index = Model::indexKey($values);
            $sourceValues[$index] ??= $values;
        }

        return array_values($sourceValues);
    }

    /**
     * Returns mandatory criteria for the target table.
     *
     * @param string $alias The target alias.
     * @return ConditionExpression|null The target constraints.
     */
    protected function getTargetConstraints(string $alias): ConditionExpression|null
    {
        return null;
    }

    /**
     * Returns the relationship that stores the links to remove.
     *
     * @return Relationship The relationship to unlink.
     */
    protected function getUnlinkRelationship(): Relationship
    {
        return $this;
    }

    /**
     * Returns a foreign key from a model alias.
     *
     * @param string $alias The model alias.
     * @return string The foreign key.
     */
    protected function modelKey(string $alias): string
    {
        $alias = $this->inflector->singularize($alias);
        $alias .= 'Id';

        return $this->inflector->underscore($alias);
    }

    /**
     * Returns a property name from a model alias.
     *
     * @param string $alias The model alias.
     * @param bool $plural Whether to use a plural name.
     * @return string The property name.
     */
    protected function propertyName(string $alias, bool $plural = false): string
    {
        if (!$plural) {
            $alias = $this->inflector->singularize($alias);
        }

        return $this->inflector->underscore($alias);
    }

    /**
     * Copies binding values to the entity holding the foreign key.
     *
     * @param Entity $parent The entity providing the binding values.
     * @param Entity $child The entity holding the foreign key.
     */
    protected function setForeignKeyValues(Entity $parent, Entity $child): void
    {
        $model = $this->isOwningSide() ? $this->getTarget() : $this->getSource();
        $values = $this->getForeignKeyValues($parent);

        foreach ($values as $field => $value) {
            if ($child->get($field) !== $value) {
                $model->setTemporaryField($child, $field, $value);
            }
        }
    }

    /**
     * Unlinks previously loaded children within the parent's transaction.
     *
     * @param iterable<template-type<TTarget, Model, 'TEntity'>> $relations The related entities.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return bool Whether the unlink was successful.
     */
    protected function unlinkRelated(
        array|Traversable $relations,
        bool $cascade = true,
        bool $events = true,
        mixed ...$options
    ): bool {
        $target = $this->getTarget();
        $nullableKeys = $this->getNullableFields();

        $options['batchSize'] ??= $this->batchSize;

        if ($this->isDependent() || $nullableKeys === []) {
            return $target->deleteMany($relations, $cascade, $events, ...$options);
        }

        foreach ($relations as $relation) {
            foreach ($nullableKeys as $key) {
                $target->setTemporaryField($relation, $key, null);
            }
        }

        return $target->saveMany($relations, ...$options, events: $events);
    }

    /**
     * Builds exclusion conditions for existing entities.
     *
     * Note: Only entities with complete primary keys contribute to the exclusion list.
     *
     * @param Model $model The Model.
     * @param Entity[] $entities The entities.
     * @return ConditionExpression|null The exclusion conditions.
     */
    protected static function excludeConditions(Model $model, array $entities): ConditionExpression|null
    {
        $primaryKeys = $model->getPrimaryKey();

        if ($primaryKeys === []) {
            return null;
        }

        $preserveValues = [];
        foreach ($entities as $entity) {
            if (!array_all($primaryKeys, $entity->hasValue(...))) {
                continue;
            }

            $preserveValues[] = $entity->extract($primaryKeys);
        }

        if ($preserveValues === []) {
            return null;
        }

        $primaryKeys = array_map(
            $model->aliasField(...),
            $primaryKeys
        );

        /**
         * @var ConditionExpression $conditions
         */
        $conditions = QueryGenerator::normalizeConditions($primaryKeys, $preserveValues);

        return new ConditionExpression()->not($conditions);
    }

    /**
     * Reduce query conditions.
     *
     * @param array<mixed>|Closure|ConditionExpression|string|null ...$conditions The conditions.
     * @return array<mixed>|Closure|ConditionExpression|string|null The reduced conditions.
     */
    protected static function reduceConditions(
        array|Closure|ConditionExpression|string|null ...$conditions
    ): array|Closure|ConditionExpression|string|null {
        $conditions = array_filter($conditions, static fn($value): bool => $value !== null);

        if ($conditions === []) {
            return null;
        }

        if (count($conditions) === 1) {
            return array_first($conditions);
        }

        $combined = [];

        foreach ($conditions as $condition) {
            if (is_array($condition)) {
                $combined = array_merge($combined, $condition);
            } else {
                $combined[] = $condition;
            }
        }

        return $combined;
    }

    /**
     * Validates a relationship key definition.
     *
     * @param string|string[] $key The key columns.
     *
     * @throws InvalidArgumentException If the key is not a non-empty list of distinct columns.
     */
    protected static function validateKey(array|string $key): void
    {
        $columns = (array) $key;

        if ($columns === [] || !array_is_list($columns)) {
            throw new InvalidArgumentException('A relationship key must be a non-empty list of columns.');
        }

        $validColumns = array_all(
            $columns,
            static fn(mixed $column): bool => is_string($column) && $column !== ''
        );

        if (!$validColumns) {
            throw new InvalidArgumentException('Relationship key columns must be non-empty strings.');
        }

        $uniqueCount = array_unique($columns) |> count(...);

        if ($uniqueCount !== count($columns)) {
            throw new InvalidArgumentException('Relationship key columns must be unique.');
        }
    }
}
