<?php
declare(strict_types=1);

namespace Fyre\TestSuite\Fixture;

use Fyre\Core\Traits\DebugTrait;
use Fyre\DB\Connection;
use Fyre\ORM\Factory;
use Fyre\ORM\Model;
use Fyre\ORM\ModelRegistry;
use Fyre\ORM\Relationship;
use Fyre\ORM\Relationships\ManyToMany;
use Fyre\ORM\Relationships\MorphTo;
use ReflectionClass;
use RuntimeException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function assert;
use function is_string;
use function preg_replace;
use function spl_object_id;
use function sprintf;
use function strtok;

use const ARRAY_FILTER_USE_BOTH;

/**
 * Provides a base class for test fixtures.
 *
 * Fixtures define a set of rows to be inserted for a model. The default model is resolved
 * from the fixture class name (stripping the `Fixture` suffix).
 */
abstract class Fixture
{
    use DebugTrait;

    /**
     * @var array<mixed>|string|null
     */
    protected array|string|null $associated = [];

    protected string $classAlias;

    /**
     * @var iterable<array<string, mixed>|Factory>
     */
    protected iterable $data = [];

    protected Model $model;

    protected ModelRegistry $modelRegistry;

    /**
     * Constructs a Fixture.
     *
     * @param ModelRegistry $modelRegistry The ModelRegistry.
     */
    public function __construct(ModelRegistry $modelRegistry)
    {
        $this->modelRegistry = $modelRegistry;
    }

    /**
     * Returns the fixture associations.
     *
     * @return array<mixed>|string|null The associated relationships.
     */
    public function associated(): array|string|null
    {
        return $this->associated;
    }

    /**
     * Returns the fixture data.
     *
     * @return iterable<array<string, mixed>|Factory> The fixture rows or factories.
     */
    public function data(): iterable
    {
        return $this->data;
    }

    /**
     * Returns the class alias for the fixture.
     *
     * @return string The class alias.
     */
    public function getClassAlias(): string
    {
        return $this->classAlias ??= (string) (new ReflectionClass(static::class)->getShortName()
            |> preg_replace('/Fixture\z/', '', ?));
    }

    /**
     * Returns the Model for the fixture.
     *
     * @return Model The Model instance.
     */
    public function getModel(): Model
    {
        return $this->model ??= $this->getClassAlias() |> $this->modelRegistry->use(...);
    }

    /**
     * Returns all tables implied by the fixture and its configured associations.
     *
     * @return string[] The table names.
     */
    public function getTables(): array
    {
        return array_map(
            static fn(Model $model): string => $model->getTable(),
            $this->getModels()
        )
            |> array_unique(...)
            |> array_values(...);
    }

    /**
     * Groups fixture tables by their models' write connections.
     *
     * @return array<int, array{connection: Connection, tables: string[]}> The fixture tables.
     */
    public function getTablesByConnection(): array
    {
        $models = $this->getModels();
        $groups = [];

        foreach ($models as $model) {
            $connection = $model->getConnection();
            $key = spl_object_id($connection);
            $groups[$key] ??= ['connection' => $connection, 'tables' => []];
            $groups[$key]['tables'][] = $model->getTable();
        }

        foreach ($groups as &$group) {
            $group['tables'] = array_unique($group['tables']) |> array_values(...);
        }

        return $groups;
    }

    /**
     * Loads the fixture data.
     *
     * Note: Entities are created with `guard: false` and `validate: false`, and are saved
     * without existence/rule checks.
     *
     * @throws RuntimeException If an entity cannot be saved.
     */
    public function run(): void
    {
        $model = $this->getModel();
        $data = $this->data();
        $associated = $this->associated();

        foreach ($data as $i => $row) {
            $entity = Factory::resolveData($row, $model, $associated)
                |> $model->newEntity(
                    ?,
                    $associated,
                    guard: false,
                    validate: false,
                    inferMorphTypes: true
                );

            if (!$model->save($entity, checkExists: false, checkRules: false)) {
                throw new RuntimeException(sprintf(
                    'Fixture entity #%d for `%s` could not be saved.',
                    $i,
                    $model->getAlias()
                ));
            }
        }
    }

    /**
     * Returns models implied by the fixture and its configured associations.
     *
     * @return Model[] The fixture models.
     */
    protected function getModels(): array
    {
        $model = $this->getModel();
        $associated = $this->associated() ?? ($model->getRelationships() |> array_keys(...));
        $associated = Model::normalizeContain($associated, $model, 'associated')['associated'];

        $models = [$model];

        $collect = static function(Model $model, array $associated) use (&$collect, &$models): void {
            foreach ($associated as $alias => $data) {
                $relationship = $model->getRelationship($alias);

                assert($relationship instanceof Relationship);

                if ($relationship instanceof ManyToMany) {
                    $models[] = $relationship->getJunction();
                }

                if ($relationship instanceof MorphTo) {
                    // A callback can select a different target for each fixture row.
                    $types = is_string($data['type'] ?? null) ?
                        [$data['type']] :
                        $relationship->getTypes() |> array_keys(...);

                    $targets = array_map($relationship->getTargetFor(...), $types);
                } else {
                    $targets = [$relationship->getTarget()];
                }

                foreach ($targets as $target) {
                    $models[] = $target;

                    $nested = $data['associated'];

                    if ($nested === []) {
                        continue;
                    }

                    if ($relationship instanceof MorphTo && !is_string($data['type'] ?? null)) {
                        // Only the selected type needs to support a nested path.
                        $nested = array_filter(
                            (array) $nested,
                            static fn(mixed $path, int|string $key): bool => $target->hasRelationship(
                                is_string($key) ? $key : (string) strtok($path, '.')
                            ),
                            ARRAY_FILTER_USE_BOTH
                        );

                        $nested = Model::normalizeContain($nested, $target, 'associated')['associated'];
                    }

                    $collect($target, $nested);
                }
            }
        };

        $collect($model, $associated);

        return $models;
    }
}
