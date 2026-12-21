<?php
declare(strict_types=1);

namespace Fyre\ORM;

use Fiber;
use Fyre\Core\Traits\DebugTrait;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Exceptions\PersistenceFailedException;
use Fyre\ORM\Relationships\MorphTo;
use InvalidArgumentException;
use ReflectionClass;

use function array_any;
use function array_filter;
use function array_keys;
use function assert;
use function count;
use function is_array;
use function preg_replace;
use function spl_object_id;
use function sprintf;

/**
 * Builds and persists entities using the normal model workflow.
 *
 * The model alias defaults to the factory's short class name without the Factory suffix.
 *
 * @template TEntity of Entity = Entity
 */
abstract class Factory
{
    use DebugTrait;

    protected const MAX_DEPTH = 64;

    /**
     * @var array<mixed>|string|null
     */
    protected array|string|null $associated = null;

    protected string $classAlias;

    /**
     * @var array<string, mixed>
     */
    protected array $state = [];

    /**
     * Selects morph types from expanded factory rows, including rows in nested collections.
     *
     * @internal
     *
     * @param Model $model The model receiving the data.
     * @param array<mixed>|string|null $associated The allowed relationships.
     * @return array<mixed> The association options for entity creation.
     */
    public static function resolveAssociations(Model $model, array|string|null $associated): array
    {
        $associated ??= $model->getRelationships() |> array_keys(...);
        $associated = Model::normalizeContain($associated, $model, 'associated')['associated'];

        foreach ($associated as $alias => $options) {
            $relationship = $model->getRelationship($alias);

            assert($relationship instanceof Relationship);

            if ($relationship instanceof MorphTo && !isset($options['type'])) {
                $field = $relationship->getTypeField();
                $associated[$alias]['type'] = static fn(array $row): string|null => $row[$field] ?? null;

                continue;
            }

            if ($options['associated'] === []) {
                continue;
            }

            $target = $relationship instanceof MorphTo ?
                $relationship->getTargetFor($options['type']) :
                $relationship->getTarget();

            $associated[$alias]['associated'] = static::resolveAssociations($target, $options['associated']);
        }

        return $associated;
    }

    /**
     * Expands factory instances in a row, preserving the concrete type of morph parents.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, mixed>|Factory $data The input data.
     * @param Model|null $model The model receiving the row.
     * @param array<mixed>|string|null $associated The relationships allowed by the caller.
     * @return array<string|TKey, mixed> The resolved data.
     *
     * @throws OrmException If a factory definition is recursive.
     */
    public static function resolveData(
        array|Factory $data,
        Model|null $model = null,
        array|string|null $associated = null
    ): array {
        if ($data instanceof Factory) {
            return $data->buildData([], $model, $associated);
        }

        return static::resolveFields($data, $model, $associated);
    }

    /**
     * Constructs a Factory.
     *
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     */
    public function __construct(
        protected ModelRegistry $modelRegistry
    ) {}

    /**
     * Returns the factory associations.
     *
     * @return array<mixed>|string|null The associated relationships.
     */
    public function associated(): array|string|null
    {
        return $this->associated;
    }

    /**
     * Builds and saves an entity, throwing on persistence failure.
     *
     * @param array<string, mixed> $overrides Field overrides.
     * @return TEntity The saved entity.
     *
     * @throws PersistenceFailedException If the save fails.
     */
    public function create(array $overrides = []): Entity
    {
        $entity = $this->make($overrides);

        $this->getModel()->saveOrFail($entity);

        return $entity;
    }

    /**
     * Builds and saves a batch through a single model transaction.
     *
     * @param int $count The number of entities.
     * @param array<string, mixed> $overrides Field overrides for each entity.
     * @return list<TEntity> The saved entities.
     *
     * @throws InvalidArgumentException If the count is negative.
     * @throws PersistenceFailedException If the save fails.
     */
    public function createMany(int $count, array $overrides = []): array
    {
        $entities = $this->makeMany($count, $overrides);

        $this->getModel()->saveManyOrFail($entities);

        return $entities;
    }

    /**
     * Returns raw input suitable for nesting in another factory's definition.
     *
     * @param array<string, mixed> $overrides Field overrides.
     * @return array<string, mixed> The merged fields.
     *
     * @throws OrmException If a factory definition is recursive.
     */
    public function data(array $overrides = []): array
    {
        return $this->buildData($overrides);
    }

    /**
     * Returns the class alias for the factory.
     *
     * @return string The model class alias.
     */
    public function getClassAlias(): string
    {
        return $this->classAlias ??= (string) (new ReflectionClass(static::class)->getShortName()
            |> preg_replace('/Factory\z/', '', ?));
    }

    /**
     * Resolves the model for this factory.
     *
     * @return Model<TEntity> The model.
     */
    public function getModel(): Model
    {
        /** @var Model<TEntity> $model */
        $model = $this->getClassAlias() |> $this->modelRegistry->use(...);

        return $model;
    }

    /**
     * Builds an unsaved entity with the model's normal parsing, guards and validation.
     *
     * @param array<string, mixed> $overrides Field overrides.
     * @return TEntity The new entity.
     */
    public function make(array $overrides = []): Entity
    {
        $model = $this->getModel();
        $associated = $this->associated();

        $data = $this->buildData($overrides, $model, $associated);
        $associated = static::resolveAssociations($model, $associated);

        return $model->newEntity($data, $associated);
    }

    /**
     * Builds an unsaved batch, evaluating the definition for each entity.
     *
     * @param int $count The number of entities.
     * @param array<string, mixed> $overrides Field overrides for each entity.
     * @return list<TEntity> The new entities.
     *
     * @throws InvalidArgumentException If the count is negative.
     */
    public function makeMany(int $count, array $overrides = []): array
    {
        if ($count < 0) {
            throw new InvalidArgumentException('The entity count cannot be negative.');
        }

        $entities = [];

        for ($i = 0; $i < $count; $i++) {
            $entities[] = $this->make($overrides);
        }

        return $entities;
    }

    /**
     * Returns a copy with additional field defaults for a named state.
     *
     * @param array<string, mixed> $fields The state fields.
     * @return static The configured factory.
     */
    public function state(array $fields): static
    {
        $factory = clone $this;
        $factory->state = [...$this->state, ...$fields];

        return $factory;
    }

    /**
     * Merges fields and resolves nested factories using the outer association selection.
     *
     * @param array<string, mixed> $overrides Field overrides.
     * @param Model|null $model The model receiving the row.
     * @param array<mixed>|string|null $associated The allowed relationships.
     * @return array<string, mixed> The resolved fields.
     *
     * @throws OrmException If a factory definition is recursive.
     */
    protected function buildData(
        array $overrides,
        Model|null $model = null,
        array|string|null $associated = null
    ): array {
        // Calls to data() inside definition() share the current build's recursion guard.
        static $paths = [];

        $fiber = Fiber::getCurrent();
        $context = $fiber ? spl_object_id($fiber) : 0;
        $key = spl_object_id($this);

        if (isset($paths[$context][$key])) {
            throw new OrmException(sprintf(
                'Circular factory definition for `%s`.',
                static::class
            ));
        }

        // A recursive definition can construct a fresh factory at each level.
        if (count($paths[$context] ?? []) >= static::MAX_DEPTH) {
            throw new OrmException(sprintf(
                'Factory nesting exceeds the maximum depth of %d.',
                static::MAX_DEPTH
            ));
        }

        $paths[$context][$key] = true;

        try {
            $data = [...$this->definition(), ...$this->state, ...$overrides];

            return static::resolveFields($data, $model ?? $this, $associated);
        } finally {
            unset($paths[$context][$key]);

            if ($paths[$context] === []) {
                unset($paths[$context]);
            }
        }
    }

    /**
     * Defines the default input for each new entity.
     *
     * @return array<string, mixed> The default fields.
     */
    abstract protected function definition(): array;

    /**
     * Checks for factory input without evaluating any definitions.
     *
     * @param mixed $value The field value.
     * @return bool Whether the value contains a factory.
     *
     * @phpstan-assert-if-true array<mixed>|Factory $value
     */
    protected static function containsFactory(mixed $value): bool
    {
        return $value instanceof Factory ||
            (is_array($value) && array_any($value, static::containsFactory(...)));
    }

    /**
     * Expands a single related row or a list of rows.
     *
     * @param array<mixed>|Factory $value The relationship input.
     * @param Relationship $relationship The relationship.
     * @param array<mixed> $associated The selected nested relationships.
     * @return array<mixed> The resolved input.
     */
    protected static function resolveAssociation(
        array|Factory $value,
        Relationship $relationship,
        array $associated
    ): array {
        $target = $relationship->getTarget();

        if (!$relationship->hasMultiple()) {
            return static::resolveData($value, $target, $associated);
        }

        $rows = $value instanceof Factory ? [$value] : $value;

        foreach ($rows as $index => $row) {
            if ($row instanceof Factory || is_array($row)) {
                $rows[$index] = static::resolveData($row, $target, $associated);
            }
        }

        return $rows;
    }

    /**
     * Resolves only fields containing factories, leaving plain input for the model.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, mixed> $data The input fields.
     * @param Factory|Model|null $source The factory or model supplying the relationships.
     * @param array<mixed>|string|null $associated The selected relationships.
     * @return array<string|TKey, mixed> The resolved fields.
     */
    protected static function resolveFields(
        array $data,
        Factory|Model|null $source,
        array|string|null $associated
    ): array {
        $fields = array_filter($data, static::containsFactory(...));

        if ($fields === []) {
            return $data;
        }

        if ($source instanceof Factory) {
            $associated = $source->associated();
            $source = $source->getModel();
        }

        if ($source && $associated !== null) {
            $associated = Model::normalizeContain($associated, $source, 'associated')['associated'];
        }

        $relationships = $source?->getRelationships() ?? [];
        $properties = [];

        foreach ($relationships as $relationship) {
            $properties[$relationship->getProperty()] = $relationship;
        }

        foreach ($fields as $key => $value) {
            $relationship = $properties[$key] ?? null;

            if (!$relationship) {
                $data[$key] = $value instanceof Factory ? $value->data() : static::resolveFields($value, null, null);

                continue;
            }

            $alias = $relationship->getName();

            if ($associated !== null && !isset($associated[$alias])) {
                unset($data[$key]);

                continue;
            }

            $nested = $associated[$alias]['associated'] ?? [];

            if (!($relationship instanceof MorphTo)) {
                $data[$key] = static::resolveAssociation($value, $relationship, $nested);

                continue;
            }

            $field = $relationship->getTypeField();
            $type = $associated[$alias]['type'] ?? $data[$field] ?? null;

            if ($value instanceof Factory) {
                $type ??= $value->getModel() |> $relationship->getTypeFor(...);
            }

            $target = $relationship->getTargetFor($type ?? '');

            if (
                ($value instanceof Factory && $value->getClassAlias() !== $target->getClassAlias()) ||
                (isset($data[$field]) && $data[$field] !== $type)
            ) {
                throw new OrmException('The factory does not match the selected morph type.');
            }

            $data[$field] = $type;
            $data[$key] = static::resolveData($value, $target, $nested);
        }

        return $data;
    }
}
