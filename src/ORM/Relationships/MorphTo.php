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
use function array_combine;
use function array_first;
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
        parent::__construct($modelRegistry, $inflector, $name, $options);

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
        $this->typeField = $options['typeField'] ?? $this->propertyName($name).'_type';

        if ($this->typeField === '' || in_array($this->typeField, (array) $this->getForeignKey(), true)) {
            throw new InvalidArgumentException('The morph type field must be distinct from the foreign key.');
        }
    }

    /**
     * Checks supplied keys and verifies existing rows in one query before attaching them.
     *
     * @internal
     *
     * @param Entity[] $entities The children or junction rows.
     * @param array<array<string, mixed>> $references The expected keys for each row.
     */
    public function checkOwnership(array $entities, array $references): void
    {
        if ($references === []) {
            return;
        }

        $keys = $this->source->getPrimaryKey();
        $columns = array_first($references) |> array_keys(...);
        $pending = [];
        $values = [];

        foreach ($entities as $i => $entity) {
            $reference = $references[$i];
            $this->checkReference($entity, $reference);

            if ($keys === [] || !array_all($keys, $entity->hasValue(...))) {
                continue;
            }

            if (!$entity->isNew() && !$entity->isDirty() && array_all($columns, $entity->hasValue(...))) {
                continue;
            }

            $index = static::indexKey($entity, $keys);
            $pending[$index][] = $reference;
            $values[$index] = $entity->extract($keys);
        }

        if ($pending === []) {
            return;
        }

        $fields = array_map($this->source->aliasField(...), $keys);
        $conditions = array_values($values) |> QueryGenerator::normalizeConditions($fields, ?);

        $rows = $this->source->find(
            fields: array_unique([...$keys, ...$columns]) |> array_values(...),
            conditions: $conditions,
            connectionType: Model::WRITE,
            events: false
        )->all();

        foreach ($rows as $row) {
            $index = static::indexKey($row, $keys);

            foreach ($pending[$index] as $reference) {
                $this->checkReference($row, $reference);
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function findRelated(array|Traversable $entities, mixed ...$options): Collection
    {
        $results = [];
        $groups = $this->groupByType($entities);

        foreach ($groups as $type => $group) {
            $type = (string) $type;

            $relationship = $this->getRelationshipFor($type);
            $related = $relationship->findRelated($group, ...$this->optionsFor($type, $options));

            foreach ($related as $entity) {
                $results[] = $entity;
            }
        }

        return new Collection($results);
    }

    /**
     * Returns the binding key for a concrete parent.
     *
     * @param Model $model The parent model.
     * @param string|string[]|null $override The binding key specified on the inverse.
     * @return string|string[] The binding key.
     */
    public function getBindingKeyFor(Model $model, array|string|null $override = null): array|string
    {
        $keys = $this->bindingKey ?? $model->getPrimaryKey();
        $foreignKeys = (array) $this->getForeignKey();

        if ($override !== null && (array) $override !== (array) $keys) {
            throw new InvalidArgumentException('The binding key conflicts with the morph inverse.');
        }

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
     * {@inheritDoc}
     *
     * @param string|string[]|null $override The foreign key specified on the inverse.
     */
    #[Override]
    public function getForeignKey(array|string|null $override = null): array|string
    {
        $this->foreignKey ??= $this->modelKey($this->name);

        if ($override !== null && (array) $override !== (array) $this->foreignKey) {
            throw new InvalidArgumentException('The foreign key conflicts with the morph inverse.');
        }

        return $this->foreignKey;
    }

    /**
     * Returns the nullable columns cleared when a reference is removed.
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
     */
    #[Override]
    public function loadRelated(array|Traversable $entities, SelectQuery|null $query = null, mixed ...$options): void
    {
        $groups = $this->groupByType($entities, hydrate: true);

        foreach ($groups as $type => $group) {
            $type = (string) $type;

            $this->getRelationshipFor($type)
                ->loadRelated($group, $query, ...$this->optionsFor($type, $options));
        }
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function saveRelated(Entity $entity, mixed ...$options): bool
    {
        $property = $this->getProperty();
        $parent = $entity->get($property);
        $fields = [$this->typeField, ...(array) $this->getForeignKey()];

        // A direct key edit invalidates the previously loaded parent.
        if (!$entity->isDirty($property) && array_any($fields, $entity->isDirty(...))) {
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

        if (!$target->save($parent, ...$options)) {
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
     * Merges shared and per-type options.
     *
     * @param array<mixed> $options The shared options.
     * @return array<mixed> The merged options.
     */
    protected function optionsFor(string $type, array $options): array
    {
        $branch = $options['byType'][$type] ?? [];
        unset($options['byType']);

        return Model::mergeContainOptions($options, $branch);
    }

    /**
     * Rejects partial links while allowing required shared keys to remain on detached rows.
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
