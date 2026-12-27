<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Closure;
use Fyre\Core\Container;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\ModelRegistry;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\Relationship;
use Fyre\Utility\Collection;
use Fyre\Utility\Inflector;
use InvalidArgumentException;
use Override;
use ReflectionMethod;
use Traversable;

use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function is_array;
use function natsort;
use function sprintf;

/**
 * Defines a many-to-many relationship.
 *
 * Uses a junction model to link source and target entities. When loading, join row data is
 * attached to each target entity under `_joinData`.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 * @template TJunction of Model = Model
 *
 * @extends Relationship<TSource, TTarget>
 */
class ManyToMany extends Relationship
{
    /**
     * @var TJunction|null
     */
    protected Model|null $junction = null;

    protected string $saveStrategy = 'replace';

    /**
     * @var array<string>|string|null
     */
    protected array|string|null $sort = null;

    /**
     * @var HasMany<TSource, TJunction>|null
     */
    protected HasMany|null $sourceRelationship = null;

    /**
     * @var string|string[]
     */
    protected array|string $targetForeignKey;

    /**
     * @var BelongsTo<TJunction, TTarget>|null
     */
    protected BelongsTo|null $targetRelationship = null;

    protected string $through;

    /**
     * Constructs a ManyToMany.
     *
     * @param Container $container The Container.
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     * @param Inflector $inflector The Inflector.
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     */
    public function __construct(
        protected Container $container,
        ModelRegistry $modelRegistry,
        Inflector $inflector,
        string $name,
        array $options = []
    ) {
        parent::__construct($modelRegistry, $inflector, $name, $options);

        if (!isset($options['through'])) {
            $aliases = [
                $this->source->getClassAlias(),
                $this->name,
            ];

            natsort($aliases);

            $options['through'] = implode('', $aliases);
        }

        $this->through = $options['through'];

        if (isset($options['saveStrategy'])) {
            $this->setSaveStrategy($options['saveStrategy']);
        }

        if (isset($options['sort'])) {
            $this->setSort($options['sort']);
        }

        if (isset($options['targetForeignKey'])) {
            $this->setTargetForeignKey($options['targetForeignKey']);
        }
    }

    /**
     * {@inheritDoc}
     *
     * Builds the JOIN sequence needed to link the source to the junction model, and the
     * junction model to the target model.
     */
    #[Override]
    public function buildJoins(array $options = []): array
    {
        $sourceJoins = $this->getSourceRelationship()->buildJoins([
            'sourceAlias' => $options['sourceAlias'] ?? null,
            'type' => $options['type'] ?? null,
        ]);

        $targetJoins = $this->getTargetRelationship()->buildJoins([
            'alias' => $options['alias'] ?? null,
            'type' => $options['type'] ?? null,
            'conditions' => $options['conditions'] ?? null,
        ]);

        return array_merge($sourceJoins, $targetJoins);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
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
        $joinProperty = $this->getTargetRelationship()->getProperty();

        return $this->getSourceRelationship()
            ->findRelated(
                $entities,
                $fields,
                $this->getTargetContain($contain),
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
            )
            ->map(static function(Entity|null $child) use ($joinProperty): Entity {
                assert($child instanceof Entity);

                $realChild = $child->get($joinProperty);
                $child->unset($joinProperty);

                $realChild->set('_joinData', $child);
                $realChild->setDirty('_joinData', false);

                return $realChild;
            });
    }

    /**
     * Returns the junction Model.
     *
     * @return TJunction The Model instance for the junction.
     */
    public function getJunction(): Model
    {
        if ($this->junction === null) {
            /** @var TJunction $junction */
            $junction = $this->modelRegistry->use($this->through);
            $this->junction = $junction;
        }

        return $this->junction;
    }

    /**
     * Returns the save strategy.
     *
     * @return string The save strategy.
     */
    public function getSaveStrategy(): string
    {
        return $this->saveStrategy;
    }

    /**
     * Returns the sort order.
     *
     * @return array<string>|string|null The sort order.
     */
    public function getSort(): array|string|null
    {
        return $this->sort;
    }

    /**
     * Returns the source relationship.
     *
     * @return HasMany<TSource, TJunction> The HasMany instance.
     */
    public function getSourceRelationship(): HasMany
    {
        return $this->sourceRelationship ??= $this->container->build(HasMany::class, [
            'name' => $this->getJunction()->getAlias(),
            'options' => [
                'source' => $this->getSource(),
                'foreignKey' => $this->getForeignKey(),
                'bindingKey' => $this->getBindingKey(),
                'dependent' => true,
                'batchSize' => $this->batchSize,
            ],
        ]);
    }

    /**
     * Returns the target foreign key.
     *
     * @return string|string[] The target foreign key.
     */
    public function getTargetForeignKey(): array|string
    {
        return $this->targetForeignKey ??= $this->modelKey($this->name);
    }

    /**
     * Returns the target relationship, reusing the junction's relationship when configured.
     *
     * @return BelongsTo<TJunction, TTarget> The BelongsTo instance.
     *
     * @throws InvalidArgumentException If the junction's relationship has an incompatible type, foreign key, or target.
     */
    public function getTargetRelationship(): BelongsTo
    {
        if ($this->targetRelationship) {
            return $this->targetRelationship;
        }

        $junction = $this->getJunction();
        $relationship = $junction->getRelationship($this->name);

        if ($relationship !== null) {
            if (
                !($relationship instanceof BelongsTo) ||
                (array) $relationship->getForeignKey() !== (array) $this->getTargetForeignKey() ||
                $relationship->getTarget() !== $this->getTarget()
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Relationship `%s` on `%s` is incompatible with the many-to-many relationship on `%s`.',
                    $this->name,
                    $junction->getAlias(),
                    $this->getSource()->getAlias()
                ));
            }

            return $this->targetRelationship = $relationship;
        }

        return $this->targetRelationship = $junction->belongsTo($this->name, [
            'classAlias' => $this->classAlias,
            'foreignKey' => $this->getTargetForeignKey(),
        ]);
    }

    /**
     * {@inheritDoc}
     *
     * @param SelectQuery<template-type<TSource, Model, 'TEntity'>>|null $query The SelectQuery.
     * @param (Closure(SelectQuery<template-type<TJunction, Model, 'TEntity'>>): SelectQuery<template-type<TJunction, Model, 'TEntity'>>)|null $callback The contain callback.
     */
    #[Override]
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

        if ($sourceValues === []) {
            foreach ($entities as $entity) {
                $entity->set($property, []);
                $entity->setDirty($property, false);
            }

            return;
        }

        $strategy ??= $this->getStrategy();
        $junction = $this->getJunction();
        [$bindingKeys, $foreignKeys] = $this->getKeyColumns();
        $sourceRelationship = $this->getSourceRelationship();
        $joinProperty = $this->getTargetRelationship()->getProperty();

        if ($fields || !($autoFields ?? true)) {
            $fields = [
                ...(array) $fields,
                ...array_map($junction->aliasField(...), $foreignKeys),
            ];
        }

        if ($query) {
            $options = array_merge($query->getOptions(), $options);

            unset($options['connectionType']);
        }

        $newQuery = $junction->find(
            $fields,
            $this->getTargetContain($contain),
            $join,
            static::reduceConditions($conditions, $this->conditions),
            $orderBy ?? (isset($this->sort) ? $this->sort : null),
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $junction->getAlias(),
            $autoFields,
            ...$options
        );

        if ($query && in_array($strategy, ['cte', 'subquery'], true)) {
            $sourceRelationship->findRelatedSubquery($newQuery, $query, $strategy === 'cte');
        } else {
            $sourceRelationship->findRelatedConditions($newQuery, $sourceValues);
        }

        if ($callback) {
            $newQuery = $callback($newQuery);
        }

        $this->applyTargetConstraints($newQuery);

        if (
            count($sourceValues) > 1 &&
            $newQuery->getLimit() !== null
        ) {
            $sourceRelationship->applyGroupLimit($newQuery);
        }

        $groups = [];
        $rows = $newQuery->toArray();

        foreach ($rows as $row) {
            $child = $row->get($joinProperty);

            assert($child instanceof Entity);

            $row->unset($joinProperty);
            $child->set('_joinData', $row);
            $child->setDirty('_joinData', false);

            $key = $row->extract($foreignKeys) |> Model::indexKey(...);
            $groups[$key][] = $child;
        }

        foreach ($entities as $entity) {
            $key = $entity->extract($bindingKeys) |> Model::indexKey(...);
            $children = [];

            foreach ($groups[$key] ?? [] as $child) {
                $children[] = clone $child;
            }

            $entity->set($property, $children);
            $entity->setDirty($property, false);
        }
    }

    /**
     * {@inheritDoc}
     *
     * Note: Each related entity may optionally contain `_joinData` (array or Entity) which
     * is used to populate junction table fields. The link keys are set as temporary values.
     */
    #[Override]
    public function saveRelated(
        Entity $entity,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        mixed ...$options
    ): bool {
        $relations = $this->getProperty() |> $entity->get(...);

        if ($relations === null) {
            return true;
        }

        $relations = array_filter(
            $relations,
            static fn(mixed $relation): bool => $relation && $relation instanceof Entity
        ) |> array_values(...);

        if ($relations === []) {
            if (
                $this->saveStrategy === 'replace' &&
                !$this->getSourceRelationship()->unlinkAll(
                    [$entity],
                    ...$options,
                    events: $events
                )
            ) {
                return false;
            }

            return true;
        }

        $target = $this->getTarget();
        $junction = $this->getJunction();
        $joinEntities = [];
        foreach ($relations as $relation) {
            $joinData = $relation->get('_joinData') ?? [];

            if ($joinData instanceof Entity) {
                $joinEntity = $joinData;
            } else if (is_array($joinData)) {
                $joinEntity = $junction->newEntity($joinData);
            } else {
                $joinEntity = $junction->newEmptyEntity();
            }

            $joinEntities[] = $joinEntity;
        }

        if (
            $this->saveStrategy === 'replace' &&
            !$this->getSourceRelationship()->unlinkAll(
                [$entity],
                ...$options,
                events: $events,
                conditions: static::excludeConditions($junction, $joinEntities)
            )
        ) {
            return false;
        }

        $options['batchSize'] ??= $this->batchSize;

        if (!$target->saveMany(
            $relations,
            $saveRelated,
            $checkRules,
            $checkExists,
            $events,
            $clean,
            ...$options
        )) {
            return false;
        }

        $sourceValues = $this->getForeignKeyValues($entity);
        $targetRelationship = $this->getTargetRelationship();
        $references = [];

        foreach ($relations as $i => $relation) {
            $targetValues = $targetRelationship->getForeignKeyValues($relation);

            // Both keys may include a shared junction column, such as tenant_id.
            $sharedValues = array_intersect_key($sourceValues, $targetValues);

            foreach ($sharedValues as $field => $value) {
                if ($targetValues[$field] !== $value) {
                    throw new InvalidArgumentException(sprintf(
                        'Conflicting values for junction column `%s`.',
                        $field
                    ));
                }
            }

            $references[] = [
                'entity' => $joinEntities[$i],
                'values' => $sourceValues + $targetValues,
            ];
        }

        $this->setJunctionValues($references);

        foreach ($relations as $i => $relation) {
            $joinEntity = $joinEntities[$i];
            $target->setTemporaryField($relation, '_joinData', $joinEntity);

            if ($clean) {
                $target->getConnection()->afterCommit($relation->cleanFields(['_joinData' => $joinEntity], ...), 200);
            }
        }

        if (!$junction->saveMany(
            $joinEntities,
            $saveRelated,
            $checkRules,
            $checkExists,
            $events,
            $clean,
            ...$options
        )) {
            return false;
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function setBatchSize(int|null $batchSize): static
    {
        $this->sourceRelationship = null;

        return parent::setBatchSize($batchSize);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function setBindingKey(array|string $bindingKey): static
    {
        $this->sourceRelationship = null;

        return parent::setBindingKey($bindingKey);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function setForeignKey(array|string $foreignKey): static
    {
        $this->sourceRelationship = null;

        return parent::setForeignKey($foreignKey);
    }

    /**
     * Sets the junction Model.
     *
     * @param TJunction $junction The Model representing the junction table.
     * @return static The ManyToMany instance.
     */
    public function setJunction(Model $junction): static
    {
        $this->junction = $junction;
        $this->sourceRelationship = null;
        $this->targetRelationship = null;

        return $this;
    }

    /**
     * Sets the save strategy.
     *
     * - `append`: Keep existing links and add new ones.
     * - `replace`: Remove existing links not present in the incoming relation set.
     *
     * @param string $saveStrategy The save strategy.
     * @return static The ManyToMany instance.
     *
     * @throws InvalidArgumentException If the strategy is not valid.
     */
    public function setSaveStrategy(string $saveStrategy): static
    {
        if (!in_array($saveStrategy, ['append', 'replace'], true)) {
            throw new InvalidArgumentException(sprintf(
                'Relationship save strategy `%s` is not valid.',
                $saveStrategy
            ));
        }

        $this->saveStrategy = $saveStrategy;

        return $this;
    }

    /**
     * Sets the sort order.
     *
     * @param array<string>|string|null $sort The sort order.
     * @return static The ManyToMany instance.
     */
    public function setSort(array|string|null $sort): static
    {
        $this->sort = $sort;

        return $this;
    }

    /**
     * Sets the target foreign key.
     *
     * @param string|string[] $targetForeignKey The target foreign key.
     * @return static The ManyToMany instance.
     *
     * @throws InvalidArgumentException If the key is not a non-empty list of distinct columns.
     */
    public function setTargetForeignKey(array|string $targetForeignKey): static
    {
        static::validateKey($targetForeignKey);

        $this->targetRelationship = null;
        $this->targetForeignKey = $targetForeignKey;

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function unlinkAll(
        array|Traversable $entities,
        bool $cascade = true,
        bool $events = true,
        array|Closure|ConditionExpression|string|null $conditions = null,
        mixed ...$options
    ): bool {
        return $this->getSourceRelationship()->unlinkAll($entities, $cascade, $events, $conditions, ...$options);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function unlinkBatch(array $entities, bool $cascade = true, bool $events = true, mixed ...$options): Entity|null
    {
        if (new ReflectionMethod($this, 'unlinkAll')->class !== self::class) {
            return parent::unlinkBatch($entities, $cascade, $events, ...$options);
        }

        return $this->getSourceRelationship()->unlinkBatch($entities, $cascade, $events, ...$options);
    }

    /**
     * Joins the target before applying limits so only matching junction rows count.
     *
     * @param array<mixed>|string|null $contain The nested relationships.
     * @return array<string, mixed> The junction query's contain options.
     */
    protected function getTargetContain(array|string|null $contain): array
    {
        return [
            $this->name => [
                ...(array) $contain,
                'strategy' => 'join',
                'type' => 'INNER',
            ],
        ];
    }

    /**
     * Assigns junction keys and registers their previous values for rollback.
     *
     * @param array<array{entity: Entity, values: array<string, mixed>}> $references The junction rows and their keys.
     */
    protected function setJunctionValues(array $references): void
    {
        $junction = $this->getJunction();

        foreach ($references as $reference) {
            foreach ($reference['values'] as $field => $value) {
                $junction->setTemporaryField($reference['entity'], $field, $value);
            }
        }
    }
}
