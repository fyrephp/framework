<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Closure;
use Fyre\Core\Container;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\QueryGenerator;
use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Model;
use Fyre\ORM\ModelRegistry;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\Relationship;
use Fyre\Utility\Collection;
use Fyre\Utility\Inflector;
use InvalidArgumentException;
use Override;
use Traversable;

use function array_all;
use function array_any;
use function array_chunk;
use function array_column;
use function array_combine;
use function array_keys;
use function array_map;
use function array_search;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;
use function strtolower;

/**
 * Resolves a single parent from a stored type and foreign key.
 *
 * @template TSource of Model = Model
 *
 * @extends Relationship<TSource, Model>
 */
class MorphTo extends Relationship
{
    protected string $typeField;

    /**
     * @var array<string, string>
     */
    protected array $types;

    /**
     * @var string[]
     */
    #[Override]
    protected array $validStrategies = ['select'];

    /**
     * Resolves a named inverse on a child or junction model.
     *
     * @param Model $model The model storing the reference.
     * @param string $name The relationship name.
     * @return self The inverse relationship.
     *
     * @throws OrmException If the named relationship is not a MorphTo.
     */
    public static function inverse(Model $model, string $name): self
    {
        $relationship = $model->getRelationship($name);

        if (!($relationship instanceof self)) {
            throw new OrmException(sprintf(
                'Relationship `%s.%s` must be a MorphTo.',
                $model->getAlias(),
                $name
            ));
        }

        return $relationship;
    }

    /**
     * Constructs a MorphTo.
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
        $foreignKey = $options['foreignKey'] ?? null;
        unset($options['foreignKey']);

        parent::__construct($modelRegistry, $inflector, $name, $options);

        $this->typeField = $options['typeField'] ?? $this->propertyName($name).'_type';
        $this->setForeignKey($foreignKey ?? $this->modelKey($name));

        $types = $options['types'] ?? [];

        if (!is_array($types) || $types === []) {
            throw new InvalidArgumentException('A morph relationship requires a non-empty type map.');
        }

        foreach ($types as $type => $alias) {
            if (!is_string($type) || $type === '' || strtolower($type) !== $type) {
                throw new InvalidArgumentException('Morph types must be non-empty lowercase strings.');
            }

            if (!is_string($alias) || $alias === '') {
                throw new InvalidArgumentException('Morph model aliases must be non-empty strings.');
            }
        }

        $uniqueCount = array_unique($types) |> count(...);

        if ($uniqueCount !== count($types)) {
            throw new InvalidArgumentException('Morph model aliases must be unique.');
        }

        $this->types = $types;
    }

    /**
     * Checks the supplied keys and verifies existing rows in batches.
     *
     * @internal
     *
     * @param array<array{entity: Entity, values: array<string, mixed>}> $references The rows and their expected keys.
     *
     * @throws OrmException If a stored row cannot be matched or has conflicting reference values.
     */
    public function checkOwnership(array $references): void
    {
        $keys = $this->source->getPrimaryKey();
        $fields = null;
        $pending = [];

        foreach ($references as $reference) {
            $entity = $reference['entity'];
            $values = $reference['values'];

            $this->checkReference($entity, $values);

            if ($keys === [] || !array_all($keys, $entity->hasValue(...))) {
                continue;
            }

            // All rows in a relationship use the same reference columns.
            $fields ??= array_keys($values);

            if (!$entity->isNew() && !$entity->isDirty() && array_all($fields, $entity->hasValue(...))) {
                continue;
            }

            $key = $entity->extract($keys);
            $index = Model::indexKey($key);

            $pending[$index]['key'] ??= $key;
            $pending[$index]['references'][] = $values;
        }

        if ($fields === null || $pending === []) {
            return;
        }

        $columns = array_unique([...$keys, ...$fields]) |> array_values(...);
        $aliases = array_map($this->source->aliasField(...), $keys);
        $pendingKeys = array_column($pending, 'key');
        $batches = Model::keyBatchSize($keys) |> array_chunk($pendingKeys, ?);

        foreach ($batches as $batch) {
            $rows = $this->source->find(
                fields: $columns,
                conditions: QueryGenerator::normalizeConditions($aliases, $batch),
                connectionType: Model::WRITE,
                events: false
            )->all();

            foreach ($rows as $row) {
                $index = $row->extract($keys) |> Model::indexKey(...);

                if (!isset($pending[$index])) {
                    throw new OrmException('Unable to match the stored row to a morph reference.');
                }

                foreach ($pending[$index]['references'] as $values) {
                    $this->checkReference($row, $values);
                }
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @param array<string, array<string, mixed>> $byType The options for each parent type.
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
        mixed $byType = [],
        mixed ...$options
    ): Collection {
        $options = $this->normalizeContain([
            'fields' => $fields,
            'contain' => $contain,
            'join' => $join,
            'conditions' => $conditions,
            'orderBy' => $orderBy,
            'groupBy' => $groupBy,
            'having' => $having,
            'limit' => $limit,
            'offset' => $offset,
            'epilog' => $epilog,
            'connectionType' => $connectionType,
            'alias' => $alias,
            'autoFields' => $autoFields,
            'byType' => $byType,
            ...$options,
        ]);

        $results = [];
        $groups = $this->groupByType($entities);

        foreach ($groups as $type => $group) {
            $type = (string) $type;

            $relationship = $this->getRelationshipFor($type);
            $related = $relationship->findRelated($group, ...$this->getOptionsFor($type, $options));

            foreach ($related as $entity) {
                $results[] = $entity;
            }
        }

        return new Collection($results);
    }

    /**
     * Returns the fixed parent model, or null when the row determines the type.
     *
     * @internal
     *
     * @param Closure|string|null $type The associated type or its resolver.
     * @return Model|null The parent model.
     */
    public function getAssociatedTarget(Closure|string|null $type): Model|null
    {
        return is_string($type) ? $this->getTargetFor($type) : null;
    }

    /**
     * Returns the binding key for a concrete parent.
     *
     * @param Model $model The parent model.
     * @return string|string[] The binding key.
     */
    public function getBindingKeyFor(Model $model): array|string
    {
        $keys = $this->bindingKey ?? $model->getPrimaryKey();
        $foreignKeys = (array) $this->getForeignKey();

        if (count((array) $keys) !== count($foreignKeys)) {
            throw new InvalidArgumentException('Relationship binding and foreign keys must have the same number of columns.');
        }

        foreach ((array) $keys as $index => $key) {
            $sourceType = $this->source->getSchema()->column($foreignKeys[$index])->type();
            $targetType = $model->getSchema()->column($key)->type();

            if ($sourceType::class !== $targetType::class) {
                throw new InvalidArgumentException('Morph binding and foreign keys must use compatible column types.');
            }
        }

        return $keys;
    }

    /**
     * Returns the nullable columns cleared when a reference is removed.
     *
     * @internal
     *
     * @return string[] The nullable columns.
     */
    #[Override]
    public function getNullableFields(): array
    {
        $nullable = parent::getNullableFields();
        $typeColumn = $this->source->getSchema()->column($this->typeField);

        if ($typeColumn->isNullable() !== ($nullable !== [])) {
            throw new OrmException('The morph type and foreign key must have matching nullability.');
        }

        return $nullable === [] ? [] : [$this->typeField, ...$nullable];
    }

    /**
     * Builds the conditions for a parent accepted by this relationship.
     *
     * @param Entity $parent The parent entity.
     * @return ConditionExpression|null The scoped conditions, or null if the parent cannot be matched.
     */
    public function getParentConditions(Entity $parent): ConditionExpression|null
    {
        $alias = $parent->getModelAlias();

        if (!$alias) {
            return null;
        }

        $model = $this->modelRegistry->use($alias);

        $type = $model->getClassAlias() |> array_search(?, $this->types, true);

        if ($type === false) {
            return null;
        }

        $keys = (array) $this->getBindingKeyFor($model);

        if (!array_all($keys, $parent->hasValue(...))) {
            return null;
        }

        $fields = (array) $this->getForeignKey() |> array_map($this->source->aliasField(...), ?);
        $values = $parent->extract($keys);

        $typeField = $this->source->aliasField($this->typeField);

        return QueryGenerator::combineConditions($fields, $values)
            ->eq($typeField, $type);
    }

    /**
     * Resolves a complete stored reference without consulting the loaded parent.
     *
     * @internal
     *
     * @param Entity $entity The referencing entity.
     * @return Model|null The referenced model, or null for missing keys.
     */
    public function getReferenceTarget(Entity $entity): Model|null
    {
        $type = $entity->get($this->typeField);

        if (!is_string($type) || !array_all((array) $this->getForeignKey(), $entity->hasValue(...))) {
            return null;
        }

        return $this->getTargetFor($type);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getTarget(): Model
    {
        throw new OrmException(sprintf(
            'Relationship `%s` requires a concrete type. Use getTargetFor() to resolve its target.',
            $this->name
        ));
    }

    /**
     * Returns the model mapped to a stored type.
     *
     * @param string $type The stored type.
     * @return Model The target model.
     *
     * @throws OrmException If the type is not mapped.
     */
    public function getTargetFor(string $type): Model
    {
        if (!isset($this->types[$type])) {
            throw new OrmException(sprintf(
                'Unknown type `%s` for morph relationship `%s`.',
                $type,
                $this->name
            ));
        }

        $alias = $this->types[$type];

        return $this->modelRegistry->use($alias, $alias);
    }

    /**
     * Returns all mapped parent models.
     *
     * @internal
     *
     * @return array<string, Model> The parent models indexed by type.
     */
    public function getTargets(): array
    {
        $targets = [];
        $types = array_keys($this->types);

        foreach ($types as $type) {
            $targets[$type] = $this->getTargetFor($type);
        }

        return $targets;
    }

    /**
     * Returns the type column.
     *
     * @return string The type column.
     */
    public function getTypeField(): string
    {
        return $this->typeField;
    }

    /**
     * Returns the stored type for a parent model.
     *
     * @param Model $model The parent model.
     * @return string The stored type.
     *
     * @throws OrmException If the model is not mapped.
     */
    public function getTypeFor(Model $model): string
    {
        $type = $model->getClassAlias() |> array_search(?, $this->types, true);

        if ($type === false) {
            throw new OrmException(sprintf(
                'Model `%s` is not mapped by morph relationship `%s`.',
                $model->getClassAlias(),
                $this->name
            ));
        }

        return $type;
    }

    /**
     * Returns the type map.
     *
     * @return array<string, string> The model aliases indexed by type.
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * Checks whether a direct key edit has invalidated the loaded parent.
     *
     * @internal
     *
     * @param Entity $entity The referencing entity.
     * @return bool Whether the stored keys take precedence over the parent.
     */
    public function hasDirectKeyChanges(Entity $entity): bool
    {
        $property = $this->getProperty();

        if ($entity->isDirty($property)) {
            return false;
        }

        $fields = [$this->typeField, ...(array) $this->getForeignKey()];

        return array_any($fields, $entity->isDirty(...));
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function hasMultiple(): bool
    {
        return false;
    }

    /**
     * Checks whether the optional reference is fully cleared.
     *
     * @internal
     *
     * @param Entity $entity The referencing entity.
     * @return bool Whether all nullable reference fields are null.
     */
    public function isDetached(Entity $entity): bool
    {
        $nullable = $this->getNullableFields();

        return $nullable !== [] && array_all(
            $nullable,
            static fn(string $field): bool => $entity->get($field) === null
        );
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function isOwningSide(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     *
     * @param array<string, array<string, mixed>> $byType The options for each parent type.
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
        mixed $byType = [],
        mixed ...$options
    ): void {
        $options = $this->normalizeContain([
            'fields' => $fields,
            'contain' => $contain,
            'join' => $join,
            'conditions' => $conditions,
            'orderBy' => $orderBy,
            'groupBy' => $groupBy,
            'having' => $having,
            'limit' => $limit,
            'offset' => $offset,
            'epilog' => $epilog,
            'strategy' => $strategy,
            'callback' => $callback,
            'connectionType' => $connectionType,
            'autoFields' => $autoFields,
            'byType' => $byType,
            ...$options,
        ]);

        $groups = $this->groupByType($entities, hydrate: true);

        foreach ($groups as $type => $group) {
            $type = (string) $type;

            $this->getRelationshipFor($type)
                ->loadRelated($group, $query, ...$this->getOptionsFor($type, $options));
        }
    }

    /**
     * Validates shared paths and normalizes nested paths against their concrete targets.
     *
     * @internal
     *
     * @param array<mixed> $options The relationship options.
     * @return array<mixed> The normalized options.
     *
     * @throws InvalidArgumentException If the options are not indexed by type.
     * @throws OrmException If a strategy or type is invalid.
     */
    public function normalizeContain(array $options): array
    {
        if (($options['strategy'] ?? 'select') !== 'select') {
            throw new OrmException('MorphTo relationships only support the select strategy.');
        }

        $shared = [];
        $branches = $options['byType'] ?? [];

        if (!is_array($branches)) {
            throw new InvalidArgumentException('Morph contain options must be indexed by type.');
        }

        if (($options['contain'] ?? []) !== []) {
            $targets = $this->getTargets();

            foreach ($targets as $type => $target) {
                $shared[$type] = Model::normalizeContain($options['contain'], $target);
            }

            $options['contain'] = [];
        }

        foreach ($branches as $type => $branch) {
            if (!is_string($type) || !is_array($branch)) {
                throw new InvalidArgumentException('Morph contain options must be indexed by type.');
            }

            if (($branch['strategy'] ?? 'select') !== 'select') {
                throw new OrmException('MorphTo relationships only support the select strategy.');
            }

            $target = $this->getTargetFor($type);
            $branches[$type]['contain'] = Model::normalizePaths($branch['contain'] ?? [], $target);
        }

        if ($shared !== [] || $branches !== []) {
            $options['byType'] = Model::mergeContain($shared, $branches);
        }

        return $options;
    }

    /**
     * Resolves the configured parent type for a row of nested data.
     *
     * @internal
     *
     * @param array<string, mixed> $data The source row.
     * @param Closure|string|null $type The configured type or its resolver.
     * @param bool $infer Whether to use a type already resolved by a factory or fixture.
     * @return string The selected type.
     *
     * @throws OrmException If the row has no selected type.
     */
    public function resolveType(array $data, Closure|string|null $type, bool $infer = false): string
    {
        if ($infer && isset($data[$this->typeField])) {
            return $data[$this->typeField];
        }

        if ($type instanceof Closure) {
            $type = $type($data);
        }

        if ($type === null) {
            throw new OrmException('Nested morph data requires an explicit associated type.');
        }

        return $type;
    }

    /**
     * {@inheritDoc}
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
        $property = $this->getProperty();
        $parent = $entity->get($property);

        if ($this->hasDirectKeyChanges($entity)) {
            $this->validateReference($entity);

            if ($parent !== null) {
                $this->source->setTemporaryField($entity, $property, null);
            }

            return true;
        }

        $parentDirty = $parent instanceof Entity && $parent->isDirty();

        if (!$entity->isDirty($property) && !$parentDirty) {
            return true;
        }

        if ($parent === null) {
            $nullable = $this->getNullableFields();

            if ($nullable === []) {
                throw new OrmException('A required morph reference cannot be cleared.');
            }

            foreach ($nullable as $field) {
                $this->source->setTemporaryField($entity, $field, null);
            }

            return true;
        }

        if (!($parent instanceof Entity) || !$parent->getModelAlias()) {
            throw new OrmException('A morph parent must be an entity with a model alias.');
        }

        $target = $parent->getModelAlias() |> $this->modelRegistry->use(...);
        $type = $this->getTypeFor($target);
        $keys = (array) $this->getBindingKeyFor($target);

        if ($this->source->getConnection() !== $target->getConnection()) {
            throw new OrmException('Morph relationships must be saved on the same connection.');
        }

        if (!$target->save(
            $parent,
            $saveRelated,
            $checkRules,
            $checkExists,
            $events,
            $clean,
            ...$options
        )) {
            return false;
        }

        if (!array_all($keys, $parent->hasValue(...))) {
            throw new OrmException('Incomplete morph reference.');
        }

        $values = [
            $this->typeField => $type,
            ...array_combine((array) $this->getForeignKey(), $parent->extract($keys)),
        ];

        foreach ($values as $field => $value) {
            if ($entity->isDirty($field) && $entity->get($field) !== $value) {
                throw new OrmException('Conflicting values for the morph reference.');
            }

            $this->source->setTemporaryField($entity, $field, $value);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function setForeignKey(array|string $foreignKey): static
    {
        if ($this->typeField === '' || in_array($this->typeField, (array) $foreignKey, true)) {
            throw new InvalidArgumentException('The morph type field must be distinct from the foreign key.');
        }

        return parent::setForeignKey($foreignKey);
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
        return true;
    }

    /**
     * Checks explicit keys against the definition on the referencing model.
     *
     * @internal
     *
     * @param Model $model The parent model.
     * @param string|string[]|null $foreignKey The configured foreign key.
     * @param string|string[]|null $bindingKey The configured binding key.
     *
     * @throws InvalidArgumentException If the keys conflict.
     */
    public function validateKeys(
        Model $model,
        array|string|null $foreignKey,
        array|string|null $bindingKey = null
    ): void {
        if ($foreignKey !== null && (array) $foreignKey !== (array) $this->getForeignKey()) {
            throw new InvalidArgumentException('The foreign key conflicts with the morph inverse.');
        }

        if ($bindingKey !== null && (array) $bindingKey !== (array) $this->getBindingKeyFor($model)) {
            throw new InvalidArgumentException('The binding key conflicts with the morph inverse.');
        }
    }

    /**
     * Rejects a child or junction row belonging to a different parent.
     *
     * @param Entity $entity The row being attached.
     * @param array<string, mixed> $reference The expected values.
     */
    protected function checkReference(Entity $entity, array $reference): void
    {
        foreach ($reference as $field => $value) {
            if ($entity->hasValue($field) && $entity->get($field) !== $value) {
                throw new OrmException('Conflicting values for the morph reference.');
            }
        }
    }

    /**
     * Merges shared and per-type options.
     *
     * @param string $type The stored type.
     * @param array<mixed> $options The shared options.
     * @return array<mixed> The merged options.
     */
    protected function getOptionsFor(string $type, array $options): array
    {
        $branch = $options['byType'][$type] ?? [];
        unset($options['byType']);

        return Model::mergeContainOptions($options, $branch);
    }

    /**
     * Builds a belongs-to relationship scoped to one group of parents.
     *
     * @param string $type The stored type.
     * @return BelongsTo The concrete relationship.
     */
    protected function getRelationshipFor(string $type): BelongsTo
    {
        $target = $this->getTargetFor($type);

        return $this->container->build(BelongsTo::class, [
            'name' => $target->getAlias(),
            'options' => [
                'source' => $this->source,
                'propertyName' => $this->getProperty(),
                'foreignKey' => $this->getForeignKey(),
                'bindingKey' => $this->getBindingKeyFor($target),
                'conditions' => $this->conditions,
                'strategy' => 'select',
            ],
        ])->setTarget($target);
    }

    /**
     * Groups complete references by type.
     *
     * @param iterable<Entity> $entities The source rows.
     * @param bool $hydrate Whether to populate missing references.
     * @return array<string, Entity[]> The groups.
     */
    protected function groupByType(array|Traversable $entities, bool $hydrate = false): array
    {
        $groups = [];
        $property = $this->getProperty();

        foreach ($entities as $entity) {
            $type = $entity->get($this->typeField);

            if ($type === null) {
                if ($hydrate) {
                    $entity->set($property, null)
                        ->setDirty($property, false);
                }

                continue;
            }

            $groups[$type][] = $entity;
        }

        return $groups;
    }

    /**
     * Rejects partial links while allowing required shared keys to remain on detached rows.
     *
     * @param Entity $entity The source entity.
     *
     * @throws OrmException If the reference is incomplete.
     */
    protected function validateReference(Entity $entity): void
    {
        if ($this->isDetached($entity)) {
            return;
        }

        $target = $this->getReferenceTarget($entity);

        if (!$target) {
            throw new OrmException('Incomplete morph reference.');
        }

        $this->getBindingKeyFor($target);
    }
}
