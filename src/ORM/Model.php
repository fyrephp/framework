<?php
declare(strict_types=1);

namespace Fyre\ORM;

use ArrayObject;
use Closure;
use Fyre\Core\Container;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\MacroTrait;
use Fyre\DB\Connection;
use Fyre\DB\ConnectionManager;
use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\QueryGenerator;
use Fyre\DB\Schema\SchemaRegistry;
use Fyre\DB\Schema\Table;
use Fyre\Event\EventListenerInterface;
use Fyre\Event\EventManager;
use Fyre\Event\Traits\EventDispatcherTrait;
use Fyre\Form\Validator;
use Fyre\ORM\Attributes\ModelAttribute;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Exceptions\PersistenceFailedException;
use Fyre\ORM\Queries\DeleteQuery;
use Fyre\ORM\Queries\InsertQuery;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\Queries\UpdateBatchQuery;
use Fyre\ORM\Queries\UpdateQuery;
use Fyre\ORM\Queries\UpsertQuery;
use Fyre\ORM\Relationships\BelongsTo;
use Fyre\ORM\Relationships\HasMany;
use Fyre\ORM\Relationships\HasOne;
use Fyre\ORM\Relationships\ManyToMany;
use Fyre\ORM\Relationships\MorphedByMany;
use Fyre\ORM\Relationships\MorphMany;
use Fyre\ORM\Relationships\MorphOne;
use Fyre\ORM\Relationships\MorphTo;
use Fyre\ORM\Relationships\MorphToMany;
use Fyre\Utility\EnumHelper;
use Fyre\Utility\Inflector;
use Generator;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use Traversable;

use function array_all;
use function array_any;
use function array_chunk;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_first;
use function array_flip;
use function array_intersect;
use function array_intersect_key;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reduce;
use function array_reverse;
use function array_values;
use function assert;
use function count;
use function ctype_upper;
use function explode;
use function get_debug_type;
use function in_array;
use function intdiv;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function iterator_to_array;
use function max;
use function preg_replace;
use function serialize;
use function sprintf;
use function strval;

use const ARRAY_FILTER_USE_KEY;

/**
 * Represents an ORM model and provides persistence/query helpers.
 *
 * @template TEntity of Entity = Entity
 */
class Model implements EventListenerInterface
{
    use DebugTrait;
    use EventDispatcherTrait;
    use MacroTrait;

    /**
     * @internal
     */
    public const KEY_PARAMETER_LIMIT = 500;

    public const READ = 'read';

    public const WRITE = 'write';

    // Keep bound writes within SQLite's traditional variable limit.
    protected const WRITE_PARAMETER_LIMIT = 999;

    protected string $alias;

    protected string|null $autoIncrementKey = null;

    protected string $classAlias;

    /**
     * @var array<string, string>
     */
    protected array $connectionKeys = [
        self::WRITE => 'default',
    ];

    /**
     * @var array<string, Connection>
     */
    protected array $connections = [];

    protected string|null $displayName = null;

    /**
     * @var string[]
     */
    protected array $primaryKey;

    /**
     * @var array<string, Relationship>
     */
    protected array $relationships = [];

    protected string|null $routeKey = null;

    /**
     * @var RuleSet<static>
     */
    protected RuleSet $rules;

    protected string $table;

    protected Validator $validator;

    /**
     * Builds an index key from ordered values, matching integer IDs to their string representations.
     *
     * @internal
     *
     * @param array<mixed> $values The key values.
     * @return string The index key.
     */
    public static function indexKey(array $values): string
    {
        return array_values($values)
            |> array_map(
                static fn(mixed $value): mixed => is_int($value) ? (string) $value : $value,
                ?
            )
            |> serialize(...);
    }

    /**
     * Merges contain data recursively.
     *
     * @param array<string, array<string, mixed>> $contain The original contain.
     * @param array<string, array<string, mixed>> $newContain The new contain.
     * @param string $containKey The key for the contains.
     * @return array<string, array<string, mixed>> The merged contain data.
     */
    public static function mergeContain(array $contain, array $newContain, string $containKey = 'contain'): array
    {
        foreach ($newContain as $name => $data) {
            if (!array_key_exists($name, $contain)) {
                $contain[$name] = $data;

                continue;
            }

            $contain[$name] = static::mergeContainOptions($contain[$name], $data, $containKey);
        }

        return $contain;
    }

    /**
     * Merges options for a single relationship or morph type.
     *
     * @param array<mixed> $options The existing options.
     * @param array<mixed> $data The additional options.
     * @param string $containKey The key for nested relationships.
     * @return array<mixed> The merged options.
     */
    public static function mergeContainOptions(array $options, array $data, string $containKey = 'contain'): array
    {
        foreach ($data as $key => $value) {
            if ($key === $containKey || $key === 'byType') {
                $options[$key] = static::mergeContain($options[$key] ?? [], $value, $containKey);
            } else if ($key === 'callback') {
                $oldValue = $options[$key] ?? null;
                if ($oldValue === null) {
                    $options[$key] = $value;
                } else if ($value !== null) {
                    $options[$key] = static fn(SelectQuery $query): SelectQuery => $oldValue($query) |> $value;
                }
            } else {
                $options[$key] = $value;
            }
        }

        return $options;
    }

    /**
     * Normalizes contain data.
     *
     * @param array<mixed>|string $contain The contain data.
     * @param Model $model The Model.
     * @param string $containKey The key for the contains.
     * @param int $depth The contain depth.
     * @return array<string, mixed> The normalized contain data.
     *
     * @throws OrmException If a relationship is not valid.
     */
    public static function normalizeContain(array|string $contain, Model $model, string $containKey = 'contain', int $depth = 0): array
    {
        $normalized = [
            $containKey => [],
        ];

        if ($contain === '' || $contain === []) {
            return $normalized;
        }

        if (is_string($contain)) {
            $contain = array_reduce(
                explode('.', $contain) |> array_reverse(...),
                static fn(array $acc, string $value): array => $value ?
                    [
                        $value => [
                            $containKey => $acc,
                        ],
                    ] :
                    $acc,
                []
            );
        }

        foreach ($contain as $key => $value) {
            if (is_numeric($key)) {
                $newContain = static::normalizeContain($value, $model, $containKey, $depth);
                $normalized[$containKey] = static::mergeContain($normalized[$containKey], $newContain[$containKey], $containKey);

                continue;
            }

            if (!is_array($value)) {
                $value = [$containKey => $value];
            }

            // A junction can supply a query-local target without modifying the shared model.
            $relationship = $value['relationship'] ?? $model->getRelationship($key);

            if (!($relationship instanceof Relationship) || $relationship->getSource() !== $model) {
                throw new OrmException(sprintf(
                    'Model `%s` does not have a relationship to `%s`.',
                    $model->getAlias(),
                    $key
                ));
            }

            // Eager loading passes resolved paths to the related query.
            if ($containKey === 'contain' && isset($value['relationship'], $value['contain'])) {
                $normalized[$containKey] = static::mergeContain($normalized[$containKey], [$key => $value]);

                continue;
            }

            if ($containKey === 'contain') {
                $value['relationship'] = $relationship;
            }

            $value[$containKey] ??= [];

            foreach ($value as $k => $v) {
                if (is_numeric($k)) {
                    $value[$containKey][] = $v;
                    unset($value[$k]);
                } else if (ctype_upper($k[0])) {
                    $value[$containKey][$k] = $v;
                    unset($value[$k]);
                }
            }

            if ($relationship instanceof MorphTo) {
                if ($containKey === 'contain') {
                    $value = $relationship->normalizeContain($value);
                } else if (is_string($value['type'] ?? null)) {
                    $target = $relationship->getTargetFor($value['type']);
                    $value[$containKey] = static::normalizeContain(
                        $value[$containKey],
                        $target,
                        $containKey,
                        $depth + 1
                    )[$containKey];
                }
            } else if ($value[$containKey] !== []) {
                $value[$containKey] = static::normalizeContain(
                    $value[$containKey],
                    $relationship->getTarget(),
                    $containKey,
                    $depth + 1
                )[$containKey];
            }

            $normalized[$containKey] = static::mergeContain($normalized[$containKey], [$key => $value], $containKey);
        }

        return $normalized;
    }

    /**
     * Constructs a Model.
     *
     * @param Container $container The Container.
     * @param ConnectionManager $connectionManager The ConnectionManager.
     * @param SchemaRegistry $schemaRegistry The SchemaRegistry.
     * @param EntityLocator $entityLocator The EntityLocator.
     * @param Inflector $inflector The Inflector.
     * @param EventManager $eventManager The EventManager.
     */
    public function __construct(
        protected Container $container,
        protected ConnectionManager $connectionManager,
        protected SchemaRegistry $schemaRegistry,
        protected EntityLocator $entityLocator,
        protected Inflector $inflector,
        EventManager $eventManager
    ) {
        $this->eventManager = $container->build(EventManager::class, [
            'parentEventManager' => $eventManager,
        ]);

        $this->eventManager->addListener($this);

        $reflection = new ReflectionClass(static::class);
        $attributes = $reflection->getAttributes(ModelAttribute::class, ReflectionAttribute::IS_INSTANCEOF);

        foreach ($attributes as $attribute) {
            $instance = $attribute->newInstance();
            $instance->loadModel($this);
        }

        $this->initialize();
    }

    /**
     * Returns a Relationship.
     *
     * @param string $name The name.
     * @return Relationship The Relationship instance.
     *
     * @throws InvalidArgumentException If the relationship does not exist.
     */
    public function __get(string $name): Relationship
    {
        if (isset($this->relationships[$name])) {
            return $this->relationships[$name];
        }

        throw new InvalidArgumentException(sprintf(
            'Model `%s` does not have a relationship to `%s`.',
            $this->getAlias(),
            $name
        ));
    }

    /**
     * Checks whether a Relationship exists.
     *
     * @param string $name The relationship name.
     * @return bool Whether the Relationship exists.
     */
    public function __isset(string $name): bool
    {
        return $this->hasRelationship($name);
    }

    /**
     * Adds a Relationship.
     *
     * @param Relationship $relationship The Relationship.
     * @return static The Model instance.
     *
     * @throws OrmException If the relationship alias or property is already used.
     */
    public function addRelationship(Relationship $relationship): static
    {
        $name = $relationship->getName();

        if (isset($this->relationships[$name])) {
            throw new OrmException(sprintf(
                'Model `%s` already has a relationship to `%s`.',
                $this->getAlias(),
                $name
            ));
        }

        $property = $relationship->getProperty();

        if ($this->getSchema()->hasColumn($property)) {
            throw new OrmException(sprintf(
                'Model `%s` relationship `%s` property conflicts with table column `%s`.',
                $this->getAlias(),
                $name,
                $property
            ));
        }

        $this->relationships[$name] = $relationship;

        return $this;
    }

    /**
     * Aliases a field name.
     *
     * @param string $field The field name.
     * @param string|null $alias The alias.
     * @return string The aliased field.
     */
    public function aliasField(string $field, string|null $alias = null): string
    {
        if (!$this->getSchema()->hasColumn($field)) {
            return $field;
        }

        $alias ??= $this->getAlias();

        return $alias.'.'.$field;
    }

    /**
     * Creates a "belongs to" relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return BelongsTo The new BelongsTo instance.
     */
    public function belongsTo(string $name, array $options = []): BelongsTo
    {
        return $this->buildRelationship(BelongsTo::class, $name, $options);
    }

    /**
     * Builds the model RuleSet.
     *
     * @param RuleSet<static> $rules The RuleSet.
     * @return RuleSet<static> The RuleSet instance.
     */
    public function buildRules(RuleSet $rules): RuleSet
    {
        return $rules;
    }

    /**
     * Builds the model Validator.
     *
     * @param Validator $validator The Validator.
     * @return Validator The Validator instance.
     */
    public function buildValidator(Validator $validator): Validator
    {
        return $validator;
    }

    /**
     * Deletes an Entity.
     *
     * @param TEntity $entity The Entity.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return bool Whether the delete was successful.
     */
    public function delete(
        Entity $entity,
        bool $cascade = true,
        bool $events = true,
        mixed ...$options
    ): bool {
        $this->checkEntities([$entity]);

        $options['cascade'] = $cascade;
        $options['events'] = $events;

        $connection = $this->getConnection();

        $connection->begin();
        $rollback = true;

        try {
            if (!$this->performDelete($entity, $options)) {
                return false;
            }

            if ($events) {
                $connection->afterCommit(
                    $this->dispatchEvent('ORM.afterDeleteCommit', ['entity' => $entity, 'options' => $options], ...),
                    100
                );
            }

            $connection->commit();
            $rollback = false;
        } finally {
            if ($rollback) {
                $connection->rollback();
            }
        }

        return true;
    }

    /**
     * Deletes all rows matching conditions.
     *
     * @param array<mixed>|Closure|ConditionExpression|string $conditions The conditions.
     * @return int The number of rows affected.
     */
    public function deleteAll(array|Closure|ConditionExpression|string $conditions): int
    {
        return $this->deleteQuery()
            ->where($conditions)
            ->execute()
            ->count();
    }

    /**
     * Deletes multiple entities.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return bool Whether the delete was successful.
     */
    public function deleteMany(
        array|Traversable $entities,
        bool $cascade = true,
        bool $events = true,
        mixed ...$options
    ): bool {
        $options['cascade'] = $cascade;
        $options['events'] = $events;

        return $this->performDeleteMany($entities, $options) === true;
    }

    /**
     * Deletes multiple entities or throws on failure.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return bool Whether the delete was successful.
     *
     * @throws PersistenceFailedException If the delete fails.
     */
    public function deleteManyOrFail(
        array|Traversable $entities,
        bool $cascade = true,
        bool $events = true,
        mixed ...$options
    ): bool {
        $options['cascade'] = $cascade;
        $options['events'] = $events;

        $result = $this->performDeleteMany($entities, $options);

        if ($result !== true) {
            throw new PersistenceFailedException(sprintf(
                'Failed to delete entities for model `%s`.',
                $this->getAlias()
            ), $result);
        }

        return true;
    }

    /**
     * Deletes an Entity or throws on failure.
     *
     * @param TEntity $entity The Entity.
     * @param bool $cascade Whether to delete related children.
     * @param bool $events Whether to trigger events.
     * @param mixed ...$options The delete options.
     * @return bool Whether the delete was successful.
     *
     * @throws PersistenceFailedException If the delete fails.
     */
    public function deleteOrFail(
        Entity $entity,
        bool $cascade = true,
        bool $events = true,
        mixed ...$options
    ): bool {
        if (!$this->delete($entity, $cascade, $events, ...$options)) {
            throw new PersistenceFailedException(sprintf(
                'Failed to delete entity for model `%s`.',
                $this->getAlias()
            ), $entity);
        }

        return true;
    }

    /**
     * Creates a new DeleteQuery.
     *
     * @param array<string, mixed> $options The options for the query.
     * @return DeleteQuery The new DeleteQuery instance.
     */
    public function deleteQuery(array $options = []): DeleteQuery
    {
        return new DeleteQuery($this, $options);
    }

    /**
     * Checks whether matching rows exist.
     *
     * @param array<mixed>|Closure|ConditionExpression|string $conditions The conditions.
     * @return bool Whether matching rows exist.
     */
    public function exists(array|Closure|ConditionExpression|string $conditions): bool
    {
        return $this->find()
            ->disableAutoFields()
            ->where($conditions)
            ->limit(1)
            ->count() > 0;
    }

    /**
     * Creates a new SelectQuery.
     *
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return SelectQuery<TEntity> The new SelectQuery instance.
     */
    public function find(
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = self::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): SelectQuery {
        return $this->selectQuery([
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
            ...$options,
        ]);
    }

    /**
     * Retrieves a single Entity.
     *
     * @param array<int|string>|int|string $primaryValues The primary key values.
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return TEntity|null The Entity instance.
     */
    public function get(
        array|int|string $primaryValues,
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = self::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): Entity|null {
        $primaryConditions = $this->primaryConditions(
            (array) $primaryValues,
            alias: true
        );

        return $this->find(
            $fields,
            $contain,
            $join,
            $conditions,
            $orderBy,
            $groupBy,
            $having,
            $limit,
            $offset,
            $epilog,
            $connectionType,
            $alias,
            $autoFields,
            ...$options
        )->where($primaryConditions)->first();
    }

    /**
     * Returns the model alias.
     *
     * @return string The model alias.
     */
    public function getAlias(): string
    {
        return $this->alias ??= $this->getClassAlias();
    }

    /**
     * Returns the table auto increment column.
     *
     * @return string|null The table auto increment column.
     */
    public function getAutoIncrementKey(): string|null
    {
        if (!$this->autoIncrementKey) {
            $schema = $this->getSchema();

            foreach ($this->getPrimaryKey() as $key) {
                $column = $schema->column($key);

                if (!$column->isAutoIncrement()) {
                    continue;
                }

                $this->autoIncrementKey = $key;
                break;
            }
        }

        return $this->autoIncrementKey;
    }

    /**
     * Returns the model class alias.
     *
     * @return string The model class alias.
     */
    public function getClassAlias(): string
    {
        return $this->classAlias ??= (string) preg_replace('/Model\z/', '', new ReflectionClass($this)->getShortName());
    }

    /**
     * Returns the Connection.
     *
     * @param string $type The connection type.
     * @return Connection The Connection instance.
     */
    public function getConnection(string $type = self::WRITE): Connection
    {
        if (!isset($this->connections[$type]) && !isset($this->connectionKeys[$type])) {
            $type = static::WRITE;
        }

        return $this->connections[$type] ??= $this->connectionManager->use($this->connectionKeys[$type] ?? $this->connectionKeys[static::WRITE]);
    }

    /**
     * Returns the display name.
     *
     * @return string The display name.
     */
    public function getDisplayName(): string
    {
        if (!$this->displayName) {
            $testColumns = array_merge(['name', 'title', 'label'], $this->getPrimaryKey());
            $columns = $this->getSchema()->columnNames();
            $matching = array_intersect($testColumns, $columns);

            $this->displayName = array_first($matching);
        }

        return (string) $this->displayName;
    }

    /**
     * Returns the Entity class.
     *
     * @return class-string<TEntity> The Entity class name.
     */
    public function getEntityClass(): string
    {
        /** @var class-string<TEntity> $entityClass */
        $entityClass = $this->getClassAlias() |> $this->entityLocator->find(...);

        return $entityClass;
    }

    /**
     * Returns the primary key(s).
     *
     * @return string[] The primary key(s).
     */
    public function getPrimaryKey(): array
    {
        return $this->primaryKey ??= $this->getSchema()->primaryKey() ?? [];
    }

    /**
     * Gets a Relationship.
     *
     * @param string $name The relationship name.
     * @return Relationship|null The Relationship instance, or null if it does not exist.
     */
    public function getRelationship(string $name): Relationship|null
    {
        return $this->relationships[$name] ?? null;
    }

    /**
     * Gets all relationships.
     *
     * @return array<string, Relationship> The relationships.
     */
    public function getRelationships(): array
    {
        return $this->relationships;
    }

    /**
     * Returns the route key.
     *
     * @return string The route key.
     */
    public function getRouteKey(): string
    {
        if (!$this->routeKey) {
            $testColumns = array_merge(['slug'], $this->getPrimaryKey());
            $columns = $this->getSchema()->columnNames();
            $matching = array_intersect($testColumns, $columns);

            $this->routeKey = array_first($matching);
        }

        return (string) $this->routeKey;
    }

    /**
     * Returns the model RuleSet.
     *
     * @return RuleSet<static> The RuleSet instance.
     */
    public function getRules(): RuleSet
    {
        return $this->rules ??= $this->container->build(RuleSet::class, ['model' => $this]) |> $this->buildRules(...);
    }

    /**
     * Returns the schema Table.
     *
     * @param string $type The connection type.
     * @return Table The Table instance.
     */
    public function getSchema(string $type = self::WRITE): Table
    {
        return $this->schemaRegistry->use($this->getConnection($type))
            ->table($this->getTable());
    }

    /**
     * Returns the table name.
     *
     * @return string The table name.
     */
    public function getTable(): string
    {
        return $this->table ??= $this->getClassAlias() |> $this->inflector->underscore(...);
    }

    /**
     * Returns the model Validator.
     *
     * @return Validator The Validator instance.
     */
    public function getValidator(): Validator
    {
        if (isset($this->validator)) {
            return $this->validator;
        }

        $validator = $this->container->build(Validator::class) |> $this->buildValidator(...);

        $this->dispatchEvent('ORM.buildValidator', ['validator' => $validator]);

        return $this->validator = $validator;
    }

    /**
     * Creates a "has many" relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return HasMany The new HasMany instance.
     */
    public function hasMany(string $name, array $options = []): HasMany
    {
        return $this->buildRelationship(HasMany::class, $name, $options);
    }

    /**
     * Creates a "has one" relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return HasOne The new HasOne instance.
     */
    public function hasOne(string $name, array $options = []): HasOne
    {
        return $this->buildRelationship(HasOne::class, $name, $options);
    }

    /**
     * Checks whether a Relationship exists.
     *
     * @param string $name The relationship name.
     * @return bool Whether the Relationship exists.
     */
    public function hasRelationship(string $name): bool
    {
        return isset($this->relationships[$name]);
    }

    /**
     * Builds a clean Entity from a parsed database row.
     *
     * @internal
     *
     * @param array<string, mixed> $data The parsed data.
     * @return TEntity The Entity.
     */
    public function hydrateEntity(array $data): Entity
    {
        if (static::class === self::class && $this->getEntityClass() === Entity::class) {
            /** @var TEntity $entity */
            $entity = $this->container->build(Entity::class, [
                'data' => $data,
                'modelAlias' => $this->getAlias(),
                'new' => false,
                'guard' => false,
                'mutate' => false,
                'clean' => true,
            ]);

            return $entity;
        }

        return $this->newEntity(
            $data,
            guard: false,
            mutate: false,
            parse: false,
            validate: false,
            clean: true,
            new: false
        );
    }

    /**
     * Initializes the Model.
     */
    public function initialize(): void {}

    /**
     * Creates a new InsertQuery.
     *
     * @return InsertQuery The new InsertQuery instance.
     */
    public function insertQuery(): InsertQuery
    {
        return new InsertQuery($this);
    }

    /**
     * Loads contained data into an Entity.
     *
     * @param TEntity $entity The Entity.
     * @param array<mixed> $contain The relationships to contain.
     * @return TEntity|null The Entity instance.
     */
    public function loadInto(Entity $entity, array $contain): Entity|null
    {
        $this->checkEntities([$entity]);

        $primaryValues = $this->getPrimaryKey() |> $entity->extract(...);

        $tempEntity = $this->get($primaryValues, contain: $contain, autoFields: false);

        if (!$tempEntity) {
            return $entity;
        }

        foreach ($this->relationships as $relationship) {
            $property = $relationship->getProperty();

            if (!$tempEntity->has($property)) {
                continue;
            }

            $value = $tempEntity->get($property);

            $entity
                ->set($property, $value)
                ->setDirty($property, false);
        }

        return $entity;
    }

    /**
     * Creates a "many to many" relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return ManyToMany The new ManyToMany instance.
     */
    public function manyToMany(string $name, array $options = []): ManyToMany
    {
        return $this->buildRelationship(ManyToMany::class, $name, $options);
    }

    /**
     * Creates a MorphedByMany relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return MorphedByMany The new relationship.
     */
    public function morphedByMany(string $name, array $options = []): MorphedByMany
    {
        return $this->buildRelationship(MorphedByMany::class, $name, $options);
    }

    /**
     * Creates a MorphMany relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return MorphMany The new relationship.
     */
    public function morphMany(string $name, array $options = []): MorphMany
    {
        return $this->buildRelationship(MorphMany::class, $name, $options);
    }

    /**
     * Creates a MorphOne relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return MorphOne The new relationship.
     */
    public function morphOne(string $name, array $options = []): MorphOne
    {
        return $this->buildRelationship(MorphOne::class, $name, $options);
    }

    /**
     * Creates a MorphTo relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return MorphTo The new relationship.
     */
    public function morphTo(string $name, array $options = []): MorphTo
    {
        return $this->buildRelationship(MorphTo::class, $name, $options);
    }

    /**
     * Creates a MorphToMany relationship.
     *
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return MorphToMany The new relationship.
     */
    public function morphToMany(string $name, array $options = []): MorphToMany
    {
        return $this->buildRelationship(MorphToMany::class, $name, $options);
    }

    /**
     * Builds a new empty Entity.
     *
     * @return TEntity The new Entity instance.
     */
    public function newEmptyEntity(): Entity
    {
        return $this->createEntity();
    }

    /**
     * Builds multiple new Entity instances using data.
     *
     * @param array<string, mixed>[] $data The data.
     * @param array<mixed>|string|null $associated The associated relationships.
     * @param array<string, bool>|null $accessible The accessible fields.
     * @param bool $guard Whether to check field accessibility.
     * @param bool $mutate Whether to allow mutations.
     * @param bool $validate Whether to validate the data.
     * @param bool $parse Whether to parse the DB schema.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param bool|null $new Whether the entity is new.
     * @param mixed ...$options The Entity options.
     * @return TEntity[] The new Entity instances.
     */
    public function newEntities(
        array $data,
        array|string|null $associated = null,
        array|null $accessible = null,
        bool $guard = true,
        bool $mutate = true,
        bool $validate = true,
        bool $parse = true,
        bool $events = true,
        bool $clean = false,
        bool|null $new = null,
        mixed ...$options
    ): array {
        return array_map(
            fn(array $values): Entity => $this->newEntity(
                $values,
                $associated,
                $accessible,
                $guard,
                $mutate,
                $validate,
                $parse,
                $events,
                $clean,
                $new,
                ...$options
            ),
            $data
        );
    }

    /**
     * Builds a new Entity using data.
     *
     * @param array<string, mixed> $data The data.
     * @param array<mixed>|string|null $associated The associated relationships.
     * @param array<string, bool>|null $accessible The accessible fields.
     * @param bool $guard Whether to check field accessibility.
     * @param bool $mutate Whether to allow mutations.
     * @param bool $validate Whether to validate the data.
     * @param bool $parse Whether to parse the DB schema.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param bool|null $new Whether the entity is new.
     * @param mixed ...$options The Entity options.
     * @return TEntity The new Entity instance.
     */
    public function newEntity(
        array $data,
        array|string|null $associated = null,
        array|null $accessible = null,
        bool $guard = true,
        bool $mutate = true,
        bool $validate = true,
        bool $parse = true,
        bool $events = true,
        bool $clean = false,
        bool|null $new = null,
        mixed ...$options
    ): Entity {
        $entity = $this->createEntity();

        $this->injectInto($entity, $data, [
            'associated' => $associated,
            'accessible' => $accessible,
            'guard' => $guard,
            'mutate' => $mutate,
            'validate' => $validate,
            'parse' => $parse,
            'events' => $events,
            'clean' => $clean,
            'new' => $new,
            ...$options,
        ]);

        return $entity;
    }

    /**
     * Parses data from the user.
     *
     * @param array<string, mixed> $data The data.
     * @return array<string, mixed> The user values.
     */
    public function parseSchema(array $data): array
    {
        $schema = $this->getSchema();

        foreach ($data as $field => $value) {
            if (!$schema->hasColumn($field)) {
                continue;
            }

            $column = $schema->column($field);
            $value = $column->type()->parse($value);
            $enumClass = $column->getEnumClass();

            $data[$field] = $enumClass ?
                EnumHelper::parseValue($enumClass, $value) :
                $value;
        }

        return $data;
    }

    /**
     * Updates multiple Entity instances using data.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param array<array<string, mixed>> $data The data.
     * @param array<mixed>|string|null $associated The associated relationships.
     * @param array<string, bool>|null $accessible The accessible fields.
     * @param bool $guard Whether to check field accessibility.
     * @param bool $mutate Whether to allow mutations.
     * @param bool $validate Whether to validate the data.
     * @param bool $parse Whether to parse the DB schema.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param bool|null $new Whether the entity is new.
     * @param mixed ...$options The Entity options.
     */
    public function patchEntities(
        array|Traversable $entities,
        array $data,
        array|string|null $associated = null,
        array|null $accessible = null,
        bool $guard = true,
        bool $mutate = true,
        bool $validate = true,
        bool $parse = true,
        bool $events = true,
        bool $clean = false,
        bool|null $new = null,
        mixed ...$options
    ): void {
        foreach ($entities as $i => $entity) {
            if (!isset($data[$i])) {
                continue;
            }

            $this->patchEntity(
                $entity,
                $data[$i],
                $associated,
                $accessible,
                $guard,
                $mutate,
                $validate,
                $parse,
                $events,
                $clean,
                $new,
                ...$options
            );
        }
    }

    /**
     * Updates an Entity using data.
     *
     * @param TEntity $entity The Entity.
     * @param array<string, mixed> $data The data.
     * @param array<mixed>|string|null $associated The associated relationships.
     * @param array<string, bool>|null $accessible The accessible fields.
     * @param bool $guard Whether to check field accessibility.
     * @param bool $mutate Whether to allow mutations.
     * @param bool $validate Whether to validate the data.
     * @param bool $parse Whether to parse the DB schema.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param bool|null $new Whether the entity is new.
     * @param mixed ...$options The Entity options.
     */
    public function patchEntity(
        Entity $entity,
        array $data,
        array|string|null $associated = null,
        array|null $accessible = null,
        bool $guard = true,
        bool $mutate = true,
        bool $validate = true,
        bool $parse = true,
        bool $events = true,
        bool $clean = false,
        bool|null $new = null,
        mixed ...$options
    ): void {
        $this->checkEntities([$entity]);

        $this->injectInto($entity, $data, [
            'associated' => $associated,
            'accessible' => $accessible,
            'guard' => $guard,
            'mutate' => $mutate,
            'validate' => $validate,
            'parse' => $parse,
            'events' => $events,
            'clean' => $clean,
            'new' => $new,
            ...$options,
        ]);
    }

    /**
     * Removes an existing Relationship.
     *
     * @param string $name The relationship name.
     * @return static The Model instance.
     */
    public function removeRelationship(string $name): static
    {
        unset($this->relationships[$name]);

        return $this;
    }

    /**
     * Resolves an Entity from a route.
     *
     * @param int|string $value The value.
     * @param string $field The field.
     * @param Entity|null $parent The parent Entity.
     * @return TEntity|null The Entity instance.
     */
    public function resolveRouteBinding(int|string $value, string $field, Entity|null $parent = null): Entity|null
    {
        $query = $this->find()
            ->where([
                $this->aliasField($field) => $value,
            ]);

        if (!$parent) {
            return $query->first();
        }

        $modelAlias = (string) $parent->getModelAlias();
        $relationship = $this->getRelationship($modelAlias);

        if ($relationship && !($relationship instanceof MorphTo)) {
            $target = $relationship->getTarget();
            $primaryKeys = $target->getPrimaryKey();
            $targetFields = array_map($target->aliasField(...), $primaryKeys);
            $primaryValues = $parent->extract($primaryKeys);
            $conditions = QueryGenerator::combineConditions($targetFields, $primaryValues);

            return $query->innerJoinWith($modelAlias, $conditions)->first();
        }

        $morphs = array_filter(
            $this->relationships,
            static fn(Relationship $relationship): bool => $relationship instanceof MorphTo
        );

        if ($morphs === []) {
            return $query->first();
        }

        $matches = array_map(
            static fn(MorphTo $morph): ConditionExpression|null => $morph->getParentConditions($parent),
            $morphs
        ) |> array_filter(...);

        if (count($matches) !== 1) {
            return null;
        }

        array_first($matches) |> $query->where(...);

        return $query->first();
    }

    /**
     * Saves an Entity.
     *
     * @param TEntity $entity The Entity.
     * @param bool $saveRelated Whether to save related entities.
     * @param bool $checkRules Whether to check model RuleSet.
     * @param bool $checkExists Whether to check if the entity exists.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param mixed ...$options The save options.
     * @return bool Whether the save was successful.
     */
    public function save(
        Entity $entity,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        mixed ...$options
    ): bool {
        $this->checkEntities([$entity]);

        if (!$entity->isNew() && !$entity->isDirty()) {
            return true;
        }

        if ($entity->hasErrors()) {
            return false;
        }

        $options['saveRelated'] = $saveRelated;
        $options['checkRules'] = $checkRules;
        $options['checkExists'] = $checkExists;
        $options['events'] = $events;
        $options['clean'] = $clean;

        if ($checkExists) {
            $this->checkExists([$entity]);
        }

        $connection = $this->getConnection();

        $connection->begin();
        $rollback = true;

        try {
            if (!$this->performSave($entity, $options)) {
                return false;
            }

            if ($events) {
                $connection->afterCommit(
                    $this->dispatchEvent('ORM.afterSaveCommit', ['entity' => $entity, 'options' => $options], ...),
                    100
                );
            }

            $connection->commit();
            $rollback = false;
        } finally {
            if ($rollback) {
                $connection->rollback();
            }
        }

        return true;
    }

    /**
     * Saves multiple entities.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param bool $saveRelated Whether to save related entities.
     * @param bool $checkRules Whether to check model RuleSet.
     * @param bool $checkExists Whether to check if the entity exists.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param int|null $batchSize The maximum number of independent entities to save together.
     * @param mixed ...$options The save options.
     * @return bool Whether the save was successful.
     */
    public function saveMany(
        array|Traversable $entities,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        int|null $batchSize = null,
        mixed ...$options
    ): bool {
        $options['saveRelated'] = $saveRelated;
        $options['checkRules'] = $checkRules;
        $options['checkExists'] = $checkExists;
        $options['events'] = $events;
        $options['clean'] = $clean;

        return $this->performSaveMany($entities, $options, $batchSize) === true;
    }

    /**
     * Saves multiple entities or throws on failure.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param bool $saveRelated Whether to save related entities.
     * @param bool $checkRules Whether to check model RuleSet.
     * @param bool $checkExists Whether to check if the entity exists.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param int|null $batchSize The maximum number of independent entities to save together.
     * @param mixed ...$options The save options.
     * @return bool Whether the save was successful.
     *
     * @throws PersistenceFailedException If the save fails.
     */
    public function saveManyOrFail(
        array|Traversable $entities,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        int|null $batchSize = null,
        mixed ...$options
    ): bool {
        $options['saveRelated'] = $saveRelated;
        $options['checkRules'] = $checkRules;
        $options['checkExists'] = $checkExists;
        $options['events'] = $events;
        $options['clean'] = $clean;

        $result = $this->performSaveMany($entities, $options, $batchSize);

        if ($result !== true) {
            throw new PersistenceFailedException(sprintf(
                'Failed to save entities for model `%s`.',
                $this->getAlias()
            ), $result);
        }

        return true;
    }

    /**
     * Saves an Entity or throws on failure.
     *
     * @param TEntity $entity The Entity.
     * @param bool $saveRelated Whether to save related entities.
     * @param bool $checkRules Whether to check model RuleSet.
     * @param bool $checkExists Whether to check if the entity exists.
     * @param bool $events Whether to trigger events.
     * @param bool $clean Whether to clean the entity.
     * @param mixed ...$options The save options.
     * @return bool Whether the save was successful.
     *
     * @throws PersistenceFailedException If the save fails.
     */
    public function saveOrFail(
        Entity $entity,
        bool $saveRelated = true,
        bool $checkRules = true,
        bool $checkExists = true,
        bool $events = true,
        bool $clean = true,
        mixed ...$options
    ): bool {
        if (!$this->save($entity, $saveRelated, $checkRules, $checkExists, $events, $clean, ...$options)) {
            throw new PersistenceFailedException(sprintf(
                'Failed to save entity for model `%s`.',
                $this->getAlias()
            ), $entity);
        }

        return true;
    }

    /**
     * Creates a new SelectQuery.
     *
     * @param array<mixed> $options The options for the query.
     * @return SelectQuery<TEntity> The new SelectQuery instance.
     */
    public function selectQuery(array $options = []): SelectQuery
    {
        /**
         * @var SelectQuery<TEntity>
         */
        return new SelectQuery($this, $options);
    }

    /**
     * Sets the model alias.
     *
     * @param string $alias The model alias.
     * @return static The Model instance.
     */
    public function setAlias(string $alias): static
    {
        $this->alias = $alias;

        return $this;
    }

    /**
     * Sets the model class alias.
     *
     * @param string $classAlias The model class alias.
     * @return static The Model instance.
     */
    public function setClassAlias(string $classAlias): static
    {
        $this->classAlias = $classAlias;

        return $this;
    }

    /**
     * Sets the Connection.
     *
     * @param Connection $connection The Connection.
     * @param string $type The connection type.
     * @return static The Model instance.
     */
    public function setConnection(Connection $connection, string $type = self::WRITE): static
    {
        $this->connections[$type] = $connection;

        return $this;
    }

    /**
     * Sets the display name.
     *
     * @param string $displayName The display name.
     * @return static The Model instance.
     */
    public function setDisplayName(string $displayName): static
    {
        $this->displayName = $displayName;

        return $this;
    }

    /**
     * Sets the model RuleSet.
     *
     * @param RuleSet<static> $rules The RuleSet.
     * @return static The Model instance.
     */
    public function setRules(RuleSet $rules): static
    {
        $this->rules = $rules;

        return $this;
    }

    /**
     * Sets the table name.
     *
     * @param string $table The table name.
     * @return static The Model instance.
     */
    public function setTable(string $table): static
    {
        $this->table = $table;

        return $this;
    }

    /**
     * Sets a temporary Entity field and restores it if the current transaction rolls back.
     *
     * @param TEntity $entity The Entity.
     * @param string $field The field name.
     * @param mixed $value The value.
     * @return static The Model instance.
     *
     * @throws OrmException If no transaction is active.
     */
    public function setTemporaryField(Entity $entity, string $field, mixed $value): static
    {
        $connection = $this->getConnection();

        if (!$connection->getSavePointLevel()) {
            throw new OrmException('Cannot set a temporary field outside a transaction.');
        }

        Closure::bind(function() use ($connection, $field): void {
            /** @var Entity $this */
            $exists = array_key_exists($field, $this->fields);
            $previous = $this->fields[$field] ?? null;
            $dirty = isset($this->dirty[$field]);
            $changed = array_key_exists($field, $this->original);

            $connection->afterRollback(function() use ($field, $exists, $previous, $dirty, $changed): void {
                if ($exists) {
                    $this->fields[$field] = $previous;
                } else {
                    unset($this->fields[$field]);
                }

                if (!$dirty) {
                    unset($this->dirty[$field]);
                }

                if (!$changed) {
                    unset($this->original[$field]);
                }
            });
        }, $entity, Entity::class)();

        $entity->set($field, $value);

        return $this;
    }

    /**
     * Sets the model Validator.
     *
     * @param Validator $validator The Validator.
     * @return static The Model instance.
     */
    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * Creates a new subquery SelectQuery.
     *
     * @param array<mixed>|string|null $fields The SELECT fields.
     * @param array<mixed>|string|null $contain The contain relationships.
     * @param array<array<string, mixed>>|null $join The JOIN tables.
     * @param array<mixed>|Closure|ConditionExpression|string|null $conditions The WHERE conditions.
     * @param array<string>|string|null $orderBy The ORDER BY fields.
     * @param string|string[]|null $groupBy The GROUP BY fields.
     * @param array<mixed>|Closure|ConditionExpression|string|null $having The HAVING conditions.
     * @param int|null $limit The LIMIT clause.
     * @param int|null $offset The OFFSET clause.
     * @param string|null $epilog The epilog.
     * @param string $connectionType The connection type.
     * @param string|null $alias The alias.
     * @param bool|null $autoFields Whether the query uses auto fields.
     * @param mixed ...$options The find options.
     * @return SelectQuery<TEntity> The new SelectQuery instance.
     */
    public function subquery(
        array|string|null $fields = null,
        array|string|null $contain = null,
        array|null $join = null,
        array|Closure|ConditionExpression|string|null $conditions = null,
        array|string|null $orderBy = null,
        array|string|null $groupBy = null,
        array|Closure|ConditionExpression|string|null $having = null,
        int|null $limit = null,
        int|null $offset = null,
        string|null $epilog = null,
        string $connectionType = self::READ,
        string|null $alias = null,
        bool|null $autoFields = null,
        mixed ...$options
    ): SelectQuery {
        return $this->selectQuery([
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
            'subquery' => true,
            ...$options,
        ]);
    }

    /**
     * Converts data to database values.
     *
     * @param array<string, mixed> $data The data.
     * @return array<string, mixed> The database values.
     */
    public function toDatabaseSchema(array $data): array
    {
        $schema = $this->getSchema();

        foreach ($data as $field => $value) {
            if (!$schema->hasColumn($field)) {
                continue;
            }

            $column = $schema->column($field);
            $value = EnumHelper::normalizeValue($value);
            $data[$field] = $column->type()->toDatabase($value);
        }

        return $data;
    }

    /**
     * Updates all rows matching conditions.
     *
     * @param array<string, mixed> $data The data to update.
     * @param array<mixed>|Closure|ConditionExpression|string $conditions The conditions.
     * @return int The number of rows affected.
     */
    public function updateAll(
        array $data,
        array|Closure|ConditionExpression|string $conditions
    ): int {
        return $this->updateQuery()
            ->set($data)
            ->where($conditions)
            ->execute()
            ->count();
    }

    /**
     * Creates a new UpdateBatchQuery.
     *
     * @return UpdateBatchQuery The new UpdateBatchQuery instance.
     */
    public function updateBatchQuery(): UpdateBatchQuery
    {
        return new UpdateBatchQuery($this);
    }

    /**
     * Creates a new UpdateQuery.
     *
     * @return UpdateQuery The new UpdateQuery instance.
     */
    public function updateQuery(): UpdateQuery
    {
        return new UpdateQuery($this);
    }

    /**
     * Creates a new UpsertQuery.
     *
     * @param string|string[]|null $conflictKeys The conflict keys.
     * @return UpsertQuery The new UpsertQuery instance.
     */
    public function upsertQuery(array|string|null $conflictKeys = null): UpsertQuery
    {
        return new UpsertQuery($this, $conflictKeys);
    }

    /**
     * Builds and registers a relationship on this model.
     *
     * @template T of Relationship
     *
     * @param class-string<T> $className The relationship class.
     * @param string $name The relationship name.
     * @param array<string, mixed> $options The relationship options.
     * @return T The new relationship.
     */
    protected function buildRelationship(string $className, string $name, array $options): Relationship
    {
        $options['source'] = $this;

        $relationship = $this->container->build($className, ['name' => $name, 'options' => $options]);

        $this->addRelationship($relationship);

        return $relationship;
    }

    /**
     * Checks whether all entities are valid for this Model.
     *
     * @param mixed[] $entities The entities.
     *
     * @throws OrmException If an entity is not valid for this Model.
     */
    protected function checkEntities(array $entities): void
    {
        $entityClass = $this->getEntityClass();

        foreach ($entities as $entity) {
            if ($entity instanceof $entityClass) {
                continue;
            }

            throw new OrmException(sprintf(
                'Model `%s` requires an entity of type `%s`, `%s` given.',
                $this->getAlias(),
                $entityClass,
                get_debug_type($entity)
            ));
        }
    }

    /**
     * Determines whether entities already exist, and marks them not new.
     *
     * @param TEntity[] $entities The entities.
     */
    protected function checkExists(array $entities): void
    {
        $primaryKeys = $this->getPrimaryKey();

        if ($primaryKeys === []) {
            return;
        }

        $values = [];
        $indexes = [];

        foreach ($entities as $i => $entity) {
            if (!$entity->isNew() || !array_all($primaryKeys, $entity->hasValue(...))) {
                continue;
            }

            $data = $entity->extract($primaryKeys);
            $index = static::indexKey($data);

            $values[$index] ??= $data;
            $indexes[$i] = $index;
        }

        if ($values === []) {
            return;
        }

        $parametersPerKey = count($primaryKeys);
        $keysPerBatch = intdiv(static::KEY_PARAMETER_LIMIT, $parametersPerKey) |> max(1, ?);
        $batches = array_chunk($values, $keysPerBatch);

        $fields = array_map($this->aliasField(...), $primaryKeys);
        $matched = [];

        foreach ($batches as $batch) {
            $query = $this->find(
                fields: $fields,
                conditions: QueryGenerator::normalizeConditions($fields, $batch),
                connectionType: static::WRITE,
                events: false
            );

            $rows = $query->disableBuffering()->all();

            foreach ($rows as $row) {
                $index = $row->extract($primaryKeys) |> static::indexKey(...);
                $matched[$index] = true;
            }
        }

        foreach ($indexes as $i => $index) {
            if (isset($matched[$index])) {
                $entities[$i]->setNew(false);
            }
        }
    }

    /**
     * Checks that all primary key values are present.
     *
     * @param array<mixed> $primaryValues The primary key values.
     *
     * @throws OrmException If primary key values are null or missing.
     */
    protected function checkPrimaryKey(array $primaryValues): void
    {
        $primaryKeys = $this->getPrimaryKey();

        if (
            $primaryKeys === [] ||
            count($primaryValues) !== count($primaryKeys) ||
            array_any(
                $primaryValues,
                static fn(mixed $value): bool => $value === null || $value === '' || $value === []
            )
        ) {
            throw new OrmException(sprintf(
                'Primary key values for model `%s` must not be null or missing.',
                $this->getAlias()
            ));
        }
    }

    /**
     * Creates an Entity.
     *
     * @return TEntity The Entity instance.
     */
    protected function createEntity(): Entity
    {
        $entity = $this->getEntityClass() |> $this->container->build(...);

        $this->getAlias() |> $entity->setModelAlias(...);

        return $entity;
    }

    /**
     * Deletes child entities.
     *
     * @param TEntity[] $entities The entities.
     * @param array<string, mixed> $options The delete options.
     * @return bool Whether the delete was successful.
     */
    protected function deleteChildren(array $entities, array $options): bool
    {
        foreach ($this->relationships as $relationship) {
            if (!$relationship->isOwningSide()) {
                continue;
            }

            if (!$relationship->unlinkAll($entities, ...$options)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dispatches a save event and returns its result if propagation stopped.
     *
     * @param string $name The event name.
     * @param TEntity $entity The Entity.
     * @param array<mixed> $options The save options.
     * @return bool|null The result, or null to continue saving.
     */
    protected function dispatchSaveEvent(string $name, Entity $entity, array $options): bool|null
    {
        $event = $this->dispatchEvent($name, ['entity' => $entity, 'options' => $options]);

        return $event->isPropagationStopped() ? (bool) $event->getResult() : null;
    }

    /**
     * Runs a save event in input order, skipping entities handled by a listener.
     *
     * @param string $name The event name.
     * @param array<int, TEntity> $entities The entities still being saved.
     * @param array<mixed> $options The save options.
     * @return TEntity|null The entity that cancelled the save, if any.
     */
    protected function dispatchSaveEvents(string $name, array &$entities, array $options): Entity|null
    {
        foreach ($entities as $i => $entity) {
            $result = $this->dispatchSaveEvent($name, $entity, $options);

            if ($result === false) {
                return $entity;
            }

            if ($result === true) {
                unset($entities[$i]);
            }
        }

        return null;
    }

    /**
     * Schedules cleanup and saves related children after the row is written.
     *
     * @param TEntity $entity The Entity.
     * @param array<mixed> $options The save options.
     * @return bool Whether the save was successful.
     */
    protected function finishSave(Entity $entity, array $options): bool
    {
        if ($options['clean']) {
            $fields = Closure::bind(function(): array {
                /** @var Entity $this */
                return $this->fields;
            }, $entity, Entity::class)();

            $this->getConnection()->afterCommit(function() use ($entity, $fields): void {
                $entity
                    ->cleanFields($fields)
                    ->setNew(false)
                    ->setModelAlias($this->getAlias());
            }, 200);
        }

        if ($options['saveRelated'] && !$this->saveChildren($entity, $options)) {
            return false;
        }

        if ($options['events']) {
            return $this->dispatchSaveEvent('ORM.afterSave', $entity, $options) ?? true;
        }

        return true;
    }

    /**
     * Injects an Entity with data.
     *
     * @param TEntity $entity The Entity.
     * @param array<string, mixed> $data The data.
     * @param array<mixed> $options The Entity options.
     */
    protected function injectInto(Entity $entity, array $data, array $options): void
    {
        $options['associated'] ??= null;
        $options['accessible'] ??= null;
        $options['guard'] ??= true;
        $options['mutate'] ??= true;
        $options['parse'] ??= true;
        $options['events'] ??= true;
        $options['validate'] ??= true;
        $options['clean'] ??= false;
        $options['new'] ??= null;

        $schema = $this->getSchema();

        if ($options['parse']) {
            if ($options['events']) {
                $data = new ArrayObject($data);
                $this->dispatchEvent('ORM.beforeParse', ['data' => $data, 'options' => $options]);
                $data = $data->getArrayCopy();
            }

            $data = $this->parseSchema($data);
        }

        $associated = null;
        if ($options['associated'] !== null) {
            $associated = static::normalizeContain($options['associated'], $this, 'associated')['associated'];
        }

        $accessible = null;
        if ($options['accessible'] && $options['guard']) {
            $accessible = $entity->getAccessible();
            foreach ($options['accessible'] as $field => $access) {
                $entity->setAccess($field, $access);
            }
        }

        $errors = [];
        if ($options['validate']) {
            $type = $entity->isNew() ? 'create' : 'update';

            $validationData = $options['guard'] ?
                array_filter(
                    $data,
                    $entity->isAccessible(...),
                    ARRAY_FILTER_USE_KEY
                ) :
                $data;

            $validator = $this->getValidator();
            $errors = $validator->validate($validationData, $type);

            $entity->setErrors($errors);
        }

        $relationships = [];
        foreach ($this->relationships as $relationship) {
            $alias = $relationship->getName();
            $property = $relationship->getProperty();

            if ($associated !== null && !isset($associated[$alias])) {
                $relationships[$property] = false;

                continue;
            }

            $relationships[$property] = $alias;
        }

        foreach ($data as $field => $value) {
            if ($options['guard'] && !$entity->isAccessible($field)) {
                continue;
            }

            if (isset($errors[$field])) {
                $entity->setInvalid($field, $value);

                continue;
            }

            if (!is_array($value) || $schema->hasColumn($field) || !isset($relationships[$field])) {
                $entity->set($field, $value, $options['guard'], $options['mutate']);

                continue;
            }

            if (!$relationships[$field]) {
                continue;
            }

            $alias = $relationships[$field];
            $relationship = $this->getRelationship($alias);

            assert($relationship instanceof Relationship);

            $relationOptions = array_merge(
                $options,
                [
                    'associated' => [],
                    'onlyIds' => false,
                ],
                $associated[$alias] ?? []
            );

            if ($relationship instanceof MorphTo) {
                $type = $relationOptions['type'] ?? null;

                if ($type instanceof Closure) {
                    $relationOptions['type'] = $type($data);
                } else if ($type === null && isset($options['morphType'])) {
                    $relationOptions['type'] = $options['morphType']($relationship, $data);
                }
            }

            if (!$relationship->hasMultiple()) {
                static::injectSingleRelation($entity, $relationship, $value, $relationOptions);
            } else if ($relationOptions['onlyIds']) {
                static::injectMultipleRelationsFromIds($entity, $relationship, $value);
            } else {
                static::injectMultipleRelations($entity, $relationship, $value, $relationOptions);
            }
        }

        if ($accessible !== null) {
            foreach ($accessible as $field => $access) {
                $entity->setAccess($field, $access);
            }
        }

        if ($options['new'] !== null) {
            $entity->setNew($options['new']);
        }

        if ($options['clean']) {
            $entity->clean();
        }

        if ($options['events'] && $options['parse']) {
            $this->dispatchEvent('ORM.afterParse', ['entity' => $entity, 'options' => $options]);
        }
    }

    /**
     * Deletes a single Entity.
     *
     * @param TEntity $entity The Entity.
     * @param array<mixed> $options The options for deleting.
     * @return bool Whether the delete was successful.
     */
    protected function performDelete(Entity $entity, array $options): bool
    {
        if ($options['events']) {
            $event = $this->dispatchEvent('ORM.beforeDelete', ['entity' => $entity, 'options' => $options]);

            if ($event->isPropagationStopped()) {
                return (bool) $event->getResult();
            }
        }

        $primaryKeys = $this->getPrimaryKey();

        if (!$entity->isNew() && $entity->extractOriginalChanged($primaryKeys) !== []) {
            throw new OrmException(sprintf(
                'Primary key values for model `%s` must not be changed.',
                $this->getAlias()
            ));
        }

        $conditions = $entity->extract($primaryKeys)
            |> $this->primaryConditions(...);

        if ($options['cascade'] && !$this->deleteChildren([$entity], $options)) {
            return false;
        }

        if (!$this->deleteAll($conditions)) {
            return false;
        }

        if ($options['events']) {
            $event = $this->dispatchEvent('ORM.afterDelete', ['entity' => $entity, 'options' => $options]);

            if ($event->isPropagationStopped()) {
                return (bool) $event->getResult();
            }
        }

        return true;
    }

    /**
     * Deletes multiple entities and returns any failed Entity.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param array<mixed> $options The delete options.
     * @return TEntity|true The failed Entity, or true on success.
     */
    protected function performDeleteMany(array|Traversable $entities, array $options): Entity|true
    {
        if (!is_array($entities)) {
            $entities = iterator_to_array($entities, false);
        }

        if ($entities === []) {
            return true;
        }

        $this->checkEntities($entities);

        $entities = array_values($entities);

        if (count($entities) === 1) {
            if (!$this->delete($entities[0], ...$options)) {
                return $entities[0];
            }

            return true;
        }

        $connection = $this->getConnection();

        $connection->begin();
        $rollback = true;

        try {
            foreach ($entities as $entity) {
                if (!$this->performDelete($entity, $options)) {
                    return $entity;
                }
            }

            if ($options['events']) {
                $connection->afterCommit(function() use ($entities, $options): void {
                    foreach ($entities as $entity) {
                        $this->dispatchEvent('ORM.afterDeleteCommit', ['entity' => $entity, 'options' => $options]);
                    }
                }, 100);
            }

            $connection->commit();
            $rollback = false;
        } finally {
            if ($rollback) {
                $connection->rollback();
            }
        }

        return true;
    }

    /**
     * Saves a single Entity.
     *
     * @param TEntity $entity The Entity.
     * @param array<mixed> $options The options for saving.
     * @return bool Whether the save was successful.
     */
    protected function performSave(Entity $entity, array $options): bool
    {
        $key = $this->saveKey($entity);

        if ($options['checkRules']) {
            if ($options['events']) {
                $result = $this->dispatchSaveEvent('ORM.beforeRules', $entity, $options);

                if ($result !== null) {
                    return $result;
                }
            }

            if (!$this->getRules()->validate($entity)) {
                return false;
            }

            if ($options['events']) {
                $result = $this->dispatchSaveEvent('ORM.afterRules', $entity, $options);

                if ($result !== null) {
                    return $result;
                }
            }
        }

        if ($options['events']) {
            $result = $this->dispatchSaveEvent('ORM.beforeSave', $entity, $options);

            if ($result !== null) {
                return $result;
            }
        }

        $data = $this->prepareSave($entity, $options);

        if ($data === false) {
            return false;
        }

        $this->writeRecord($entity, $key, $data);

        return $this->finishSave($entity, $options);
    }

    /**
     * Checks the rules for a batch before writing compatible rows together.
     *
     * @param non-empty-list<TEntity> $entities The entities.
     * @param array<mixed> $options The save options.
     * @return TEntity|true The failed Entity, or true on success.
     */
    protected function performSaveBatch(array $entities, array $options): Entity|true
    {
        if (count($entities) === 1) {
            return $this->performSave($entities[0], $options) ? true : $entities[0];
        }

        $keys = array_map($this->saveKey(...), $entities);

        if (!$options['checkRules']) {
            return $this->saveRecords($entities, $keys, $options);
        }

        if ($options['events']) {
            $cancelled = $this->dispatchSaveEvents('ORM.beforeRules', $entities, $options);

            if ($cancelled) {
                return $cancelled;
            }

            if ($entities === []) {
                return true;
            }
        }

        $failed = $this->getRules()->validateMany($entities);

        foreach ($entities as $i => $entity) {
            if (isset($failed[$i])) {
                return $entity;
            }

            if (!$options['events']) {
                continue;
            }

            $result = $this->dispatchSaveEvent('ORM.afterRules', $entity, $options);

            if ($result === false) {
                return $entity;
            }

            if ($result === true) {
                unset($entities[$i]);
            }
        }

        return $this->saveRecords($entities, $keys, $options);
    }

    /**
     * Saves multiple entities and returns any failed Entity.
     *
     * @param iterable<TEntity> $entities The entities.
     * @param array<mixed> $options The save options.
     * @param int|null $batchSize The maximum number of independent entities to save together.
     * @return TEntity|true The failed Entity, or true on success.
     */
    protected function performSaveMany(
        array|Traversable $entities,
        array $options,
        int|null $batchSize = null
    ): Entity|true {
        if ($batchSize !== null && $batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be greater than zero.');
        }

        if (!is_array($entities)) {
            $entities = iterator_to_array($entities, false);
        }

        if ($entities === []) {
            return true;
        }

        $this->checkEntities($entities);

        $entities = array_filter(
            $entities,
            static fn(Entity $entity): bool => $entity->isNew() || $entity->isDirty()
        ) |> array_values(...);

        if ($entities === []) {
            return true;
        }

        if (count($entities) === 1) {
            if (!$this->save($entities[0], ...$options)) {
                return $entities[0];
            }

            return true;
        }

        foreach ($entities as $entity) {
            if ($entity->hasErrors()) {
                return $entity;
            }
        }

        if ($options['checkExists']) {
            $this->checkExists($entities);
        }

        $connection = $this->getConnection();

        $connection->begin();
        $rollback = true;

        try {
            if ($batchSize > 1) {
                $batches = $this->saveBatches($entities, $batchSize, $options['checkRules']);

                foreach ($batches as $batch) {
                    $result = $this->performSaveBatch($batch, $options);

                    if ($result !== true) {
                        return $result;
                    }
                }
            } else {
                foreach ($entities as $entity) {
                    if (!$this->performSave($entity, $options)) {
                        return $entity;
                    }
                }
            }

            if ($options['events']) {
                $connection->afterCommit(function() use ($entities, $options): void {
                    foreach ($entities as $entity) {
                        $this->dispatchEvent('ORM.afterSaveCommit', ['entity' => $entity, 'options' => $options]);
                    }
                }, 100);
            }

            $connection->commit();
            $rollback = false;
        } finally {
            if ($rollback) {
                $connection->rollback();
            }
        }

        return true;
    }

    /**
     * Saves required parents and converts the resulting dirty fields for storage.
     *
     * @param TEntity $entity The Entity.
     * @param array<mixed> $options The save options.
     * @return array<string, mixed>|false The row data, or false if a parent save failed.
     */
    protected function prepareSave(Entity $entity, array $options): array|false
    {
        if ($options['saveRelated'] && !$this->saveParents($entity, $options)) {
            return false;
        }

        $primaryKeys = $this->getPrimaryKey();

        if (!$entity->isNew() && $entity->extractOriginalChanged($primaryKeys) !== []) {
            throw new OrmException(sprintf(
                'Primary key values for model `%s` must not be changed.',
                $this->getAlias()
            ));
        }

        return $this->getSchema()->columnNames()
            |> $entity->extractDirty(...)
            |> $this->toDatabaseSchema(...);
    }

    /**
     * Builds conditions from primary key values.
     *
     * @param array<mixed> $primaryValues The primary key values.
     * @param bool $alias Whether to alias the primary key fields.
     * @return ConditionExpression The primary key conditions.
     *
     * @throws OrmException If primary key values are null or missing.
     */
    protected function primaryConditions(array $primaryValues, bool $alias = false): ConditionExpression
    {
        $this->checkPrimaryKey($primaryValues);

        $primaryKeys = $this->getPrimaryKey();

        if ($alias) {
            $primaryKeys = array_map(
                $this->aliasField(...),
                $primaryKeys
            );
        }

        return QueryGenerator::combineConditions($primaryKeys, $primaryValues);
    }

    /**
     * Limits each group to the number of rows its rules can check together.
     *
     * @param list<TEntity> $entities The entities.
     * @param positive-int $batchSize The requested batch size.
     * @param bool $checkRules Whether to apply rule batch limits.
     * @return Generator<int, non-empty-list<TEntity>> The batches in input order.
     */
    protected function saveBatches(array $entities, int $batchSize, bool $checkRules): Generator
    {
        $batches = array_chunk($entities, $batchSize);

        foreach ($batches as $batch) {
            $limit = $checkRules ? $this->getRules()->batchSize($batch) : $batchSize;

            if ($limit >= count($batch)) {
                yield $batch;
            } else {
                yield from array_chunk($batch, $limit);
            }
        }
    }

    /**
     * Saves child entities for an entity.
     *
     * @param TEntity $entity The Entity.
     * @param array<string, mixed> $options The save options.
     * @return bool Whether the save was successful.
     */
    protected function saveChildren(Entity $entity, array $options): bool
    {
        foreach ($this->relationships as $relationship) {
            if (!$relationship->isOwningSide()) {
                continue;
            }

            if (!$relationship->saveRelated($entity, ...$options)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Captures the original update key before rules and save events run.
     *
     * @param TEntity $entity The Entity.
     * @return array<string, mixed>|null The key values, or null for inserts.
     */
    protected function saveKey(Entity $entity): array|null
    {
        if ($entity->isNew()) {
            return null;
        }

        $key = $this->getPrimaryKey() |> $entity->extract(...);

        $this->checkPrimaryKey($key);

        return $key;
    }

    /**
     * Saves parent entities for an entity.
     *
     * @param TEntity $entity The Entity.
     * @param array<string, mixed> $options The save options.
     * @return bool Whether the save was successful.
     */
    protected function saveParents(Entity $entity, array $options): bool
    {
        foreach ($this->relationships as $relationship) {
            if ($relationship->isOwningSide()) {
                continue;
            }

            if (!$relationship->saveRelated($entity, ...$options)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Writes rows after their integrity rules have passed.
     *
     * @param array<int, TEntity> $entities The entities.
     * @param array<int, array<string, mixed>|null> $keys The original update keys.
     * @param array<mixed> $options The save options.
     * @return TEntity|true The failed Entity, or true on success.
     */
    protected function saveRecords(array $entities, array $keys, array $options): Entity|true
    {
        if ($options['events']) {
            $cancelled = $this->dispatchSaveEvents('ORM.beforeSave', $entities, $options);

            if ($cancelled) {
                return $cancelled;
            }
        }

        if ($entities === []) {
            return true;
        }

        $rows = [];

        foreach ($entities as $i => $entity) {
            $row = $this->prepareSave($entity, $options);

            if ($row === false) {
                return $entity;
            }

            if ($entity->isNew()) {
                $keys[$i] = null;
            } else if ($row === []) {
                continue;
            } else {
                $keys[$i] ??= $this->saveKey($entity);
            }

            $rows[$i] = $row;
        }

        foreach ($this->writeBatches($rows, $keys) as $batch) {
            $this->writeBatch($batch, $keys, $entities);
        }

        foreach ($entities as $entity) {
            if (!$this->finishSave($entity, $options)) {
                return $entity;
            }
        }

        return true;
    }

    /**
     * Persists one group of rows using the original input positions.
     *
     * @param non-empty-array<int, array<string, mixed>> $rows The dirty database values.
     * @param array<int, array<string, mixed>|null> $keys The original update keys.
     * @param array<int, TEntity> $entities The entities.
     */
    protected function writeBatch(array $rows, array $keys, array $entities): void
    {
        $first = array_key_first($rows);

        if (count($rows) === 1) {
            $this->writeRecord($entities[$first], $keys[$first], $rows[$first]);

            return;
        }

        if ($keys[$first] === null) {
            $this->insertQuery()
                ->values(array_values($rows))
                ->execute();

            $connection = $this->getConnection();

            foreach ($rows as $i => $row) {
                $connection->afterRollback($entities[$i]->setNew(true, ...));
            }

            return;
        }

        $data = [];

        foreach ($rows as $i => $row) {
            $data[] = $keys[$i] + $row;
        }

        $this->updateBatchQuery()
            ->set($data, $this->getPrimaryKey())
            ->execute();
    }

    /**
     * Groups consecutive writes with matching columns and distinct keys.
     *
     * @param array<int, array<string, mixed>> $rows The dirty database values.
     * @param array<int, array<string, mixed>|null> $keys The original update keys.
     * @return Generator<int, non-empty-array<int, array<string, mixed>>> The rows for each statement.
     */
    protected function writeBatches(array $rows, array $keys): Generator
    {
        $primaryKeys = $this->getPrimaryKey() |> array_flip(...);
        $batch = [];
        $indexes = [];

        foreach ($rows as $i => $row) {
            $insert = $keys[$i] === null;
            $key = $keys[$i] ?? array_intersect_key($row, $primaryKeys);
            $limit = $this->writeBatchSize($row, $key, $insert);
            $index = static::indexKey($key);

            if ($batch !== []) {
                $first = array_key_first($batch);
                $inserting = $keys[$first] === null;

                if (
                    $insert !== $inserting ||
                    array_keys($batch[$first]) !== array_keys($row) ||
                    isset($indexes[$index]) ||
                    count($batch) >= $limit
                ) {
                    yield $batch;

                    $batch = [];
                    $indexes = [];
                }
            }

            if ($limit === 1) {
                yield [$i => $row];

                continue;
            }

            $batch[$i] = $row;
            $indexes[$index] = true;
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * Limits writes by the number of bound parameters and the available keys.
     *
     * @param array<string, mixed> $row The dirty database values.
     * @param array<string, mixed> $key The primary key values.
     * @param bool $insert Whether to insert the row.
     * @return positive-int The maximum number of rows.
     */
    protected function writeBatchSize(array $row, array $key, bool $insert): int
    {
        if ($insert) {
            $primaryKeys = $this->getPrimaryKey();

            if ($key === [] || count($key) !== count($primaryKeys) || in_array(null, $key, true)) {
                return 1;
            }

            $parameters = count($row);
        } else {
            $columns = array_diff_key($row, $key) |> count(...);

            if ($columns === 0) {
                return 1;
            }

            // Each CASE binds the key and value. The WHERE clause binds the key again.
            $keySize = count($key);
            $parameters = $columns * ($keySize + 1) + $keySize;
        }

        return intdiv(static::WRITE_PARAMETER_LIMIT, $parameters) |> max(1, ?);
    }

    /**
     * Writes a single row and assigns any database-generated key values.
     *
     * @param TEntity $entity The Entity.
     * @param array<string, mixed>|null $key The original update key.
     * @param array<string, mixed> $data The dirty database values.
     */
    protected function writeRecord(Entity $entity, array|null $key, array $data): void
    {
        if (!$entity->isNew()) {
            if ($data !== []) {
                $key ??= $this->saveKey($entity);
                assert($key !== null);

                $conditions = $this->getPrimaryKey() |> QueryGenerator::combineConditions(?, $key);
                $this->updateAll($data, $conditions);
            }

            return;
        }

        $newData = $this->insertQuery()
            ->values([$data])
            ->execute()
            ->fetch() ?? [];

        $this->getConnection()->afterRollback($entity->setNew(true, ...));

        $schema = $this->getSchema();
        $primaryKeys = $this->getPrimaryKey();
        $autoIncrementKey = $this->getAutoIncrementKey();

        foreach ($primaryKeys as $primaryKey) {
            $primaryKey = (string) $primaryKey;

            if ($entity->hasValue($primaryKey)) {
                continue;
            }

            if (array_key_exists($primaryKey, $newData)) {
                $value = $newData[$primaryKey];
            } else if ($primaryKey === $autoIncrementKey) {
                $value = $this->getConnection()->insertId();
            } else {
                continue;
            }

            $value = $schema->column($primaryKey)
                ->type()
                ->parse($value);

            $this->setTemporaryField($entity, $primaryKey, $value);
        }
    }

    /**
     * Injects an Entity with multiple related entities.
     *
     * @param Entity $entity The Entity.
     * @param Relationship $relationship The Relationship.
     * @param (array<string, mixed>|scalar)[] $data The data.
     * @param array<string, mixed> $options The Entity options.
     */
    protected static function injectMultipleRelations(Entity $entity, Relationship $relationship, array $data = [], array $options = []): void
    {
        $field = $relationship->getProperty();

        if ($data === []) {
            $entity->set($field, []);

            return;
        }

        $target = $relationship->getTarget();
        $targetKeys = $target->getPrimaryKey();
        $firstKey = array_first($targetKeys);

        $currentRelations = $entity->get($field) ?? [];
        $indexedRelations = [];

        foreach ($currentRelations as $current) {
            if ($current instanceof Entity) {
                // Match the string comparisons used by array_diff_assoc() for single relations.
                $index = $current->extract($targetKeys)
                    |> array_map(strval(...), ?)
                    |> static::indexKey(...);

                $indexedRelations[$index] ??= $current;
            }
        }

        $relations = [];
        foreach ($data as $value) {
            if (!is_array($value)) {
                assert(is_string($firstKey));

                $value = [$firstKey => $value];
            }

            $relation = null;

            if ($indexedRelations !== [] && array_all($targetKeys, array_key_exists(?, $value))) {
                $index = array_map(
                    static fn(string $key): string => (string) $value[$key],
                    $targetKeys
                ) |> static::indexKey(...);

                $relation = $indexedRelations[$index] ?? null;
            }

            if ($relation) {
                $target->patchEntity($relation, $value, ...$options);
            } else {
                $relation = $target->newEntity($value, ...$options);
            }

            if (
                isset($value['_joinData']) &&
                is_array($value['_joinData']) &&
                $relationship instanceof ManyToMany
            ) {
                $joinRelation = $relationship->getJunction()
                    ->newEntity($value['_joinData'], ...array_merge($options, ['associated' => []]));
                $relation->set('_joinData', $joinRelation);
            }

            $relations[] = $relation;
        }

        $entity->set($field, $relations);
    }

    /**
     * Injects an Entity with multiple related entities from IDs.
     *
     * @param Entity $entity The Entity.
     * @param Relationship $relationship The Relationship.
     * @param (array<string, mixed>|scalar)[] $data The data.
     */
    protected static function injectMultipleRelationsFromIds(Entity $entity, Relationship $relationship, array $data = []): void
    {
        $target = $relationship->getTarget();
        $targetKeys = $target->getPrimaryKey();
        $field = $relationship->getProperty();

        $firstKey = array_first($targetKeys);
        $targetKeysIndex = array_flip($targetKeys);

        $targetValues = [];

        foreach ($data as $value) {
            if (!is_array($value)) {
                assert(is_string($firstKey));

                $value = [$firstKey => $value];
            }

            if (array_intersect_key($targetKeysIndex, $value) === []) {
                continue;
            }

            $targetValues[] = array_map(
                static fn(string $targetKey): mixed => $value[$targetKey] ?? null,
                $targetKeys
            );
        }

        if ($targetValues === []) {
            $entity->set($field, []);

            return;
        }

        $targetKeys = array_map(
            $target->aliasField(...),
            $targetKeys
        );

        /**
         * @var ConditionExpression $targetConditions
         */
        $targetConditions = QueryGenerator::normalizeConditions($targetKeys, $targetValues);

        $relations = $target->find()
            ->where($targetConditions)
            ->all()
            ->toArray();

        $entity->set($field, $relations);
    }

    /**
     * Injects an Entity with a single related entity.
     *
     * @param Entity $entity The Entity.
     * @param Relationship $relationship Relationship The Relationship.
     * @param array<string, mixed> $data The data.
     * @param array<string, mixed> $options The Entity options.
     */
    protected static function injectSingleRelation(Entity $entity, Relationship $relationship, array $data = [], array $options = []): void
    {
        $field = $relationship->getProperty();
        $relation = $entity->get($field);

        if ($relationship instanceof MorphTo) {
            if (!isset($options['type'])) {
                throw new OrmException('Nested morph data requires an explicit associated type.');
            }

            $target = $relationship->getTargetFor($options['type']);
            unset($options['type']);

            if ($relation instanceof Entity && $relation->getModelAlias() !== $target->getAlias()) {
                $relation = null;
            }
        } else {
            $target = $relationship->getTarget();
        }

        $targetKeys = $target->getPrimaryKey();

        if ($relation instanceof Entity && array_diff_assoc($relation->extract($targetKeys), $data) === []) {
            $target->patchEntity($relation, $data, ...$options);
        } else {
            $relation = $target->newEntity($data, ...$options);
        }

        $entity->set($field, $relation);
    }
}
