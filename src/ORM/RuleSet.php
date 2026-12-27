<?php
declare(strict_types=1);

namespace Fyre\ORM;

use Closure;
use Fyre\Core\Container;
use Fyre\Core\Lang;
use Fyre\Core\Traits\DebugTrait;
use Fyre\Core\Traits\StaticMacroTrait;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\Rules\BatchRuleInterface;
use Fyre\ORM\Rules\ExistsIn;
use Fyre\ORM\Rules\IsUnique;

use function array_intersect;
use function count;
use function implode;
use function max;
use function min;

/**
 * Provides reusable ORM rules for entity/model integrity checks.
 *
 * Note: Rule checks short-circuit when possible (e.g. empty field lists, not-dirty fields),
 * and query-based rules disable ORM events when checking constraints.
 *
 * @template TModel of Model = Model
 */
class RuleSet
{
    use DebugTrait;
    use StaticMacroTrait;

    /**
     * @var (BatchRuleInterface|Closure)[]
     */
    protected array $rules = [];

    /**
     * Creates an "exists in" rule.
     *
     * @param string[] $fields The fields.
     * @param string $name The relationship name.
     * @param bool|null $allowNullableNulls Whether to allow null values.
     * @param string[]|null $targetFields The target fields.
     * @param (Closure(SelectQuery): SelectQuery)|null $callback The query callback.
     * @param string|null $message The validation message.
     * @return ExistsIn The rule.
     */
    public static function existsIn(
        array $fields,
        string $name,
        bool|null $allowNullableNulls = null,
        array|null $targetFields = null,
        Closure|null $callback = null,
        string|null $message = null
    ): ExistsIn {
        return new ExistsIn($fields, $name, $allowNullableNulls, $targetFields, $callback, $message);
    }

    /**
     * Creates an "is clean" rule.
     *
     * @param string[] $fields The fields.
     * @param string|null $message The validation message.
     * @return Closure The rule.
     */
    public static function isClean(
        array $fields,
        string|null $message = null
    ): Closure {
        return function(Entity $entity, Lang $lang) use ($fields, $message): bool {
            if ($fields === []) {
                return true;
            }

            if ($entity->isNew()) {
                return true;
            }

            $dirty = array_intersect($fields, $entity->getDirty());

            if ($dirty === []) {
                return true;
            }

            $message ??= $lang->get('RuleSet.isClean', [
                'fields' => implode(', ', $fields),
            ]) ?? 'invalid';

            foreach ($dirty as $field) {
                $entity->setError($field, $message);
            }

            return false;
        };
    }

    /**
     * Creates an "is unique" rule.
     *
     * @param string[] $fields The fields.
     * @param bool $allowMultipleNulls Whether to allow multiple null values.
     * @param (Closure(SelectQuery): SelectQuery)|null $callback The query callback.
     * @param string|null $message The validation message.
     * @return IsUnique The rule.
     */
    public static function isUnique(
        array $fields,
        bool $allowMultipleNulls = true,
        Closure|null $callback = null,
        string|null $message = null
    ): IsUnique {
        return new IsUnique($fields, $allowMultipleNulls, $callback, $message);
    }

    /**
     * Constructs a RuleSet.
     *
     * @param Container $container The Container.
     * @param TModel $model The Model.
     */
    public function __construct(
        protected Container $container,
        protected Model $model
    ) {}

    /**
     * Adds a rule.
     *
     * @param BatchRuleInterface|Closure $rule The rule.
     * @return static The RuleSet instance.
     */
    public function add(BatchRuleInterface|Closure $rule): static
    {
        $this->rules[] = $rule;

        return $this;
    }

    /**
     * Returns the smallest batch limit required by the registered rules.
     *
     * @internal
     *
     * @param Entity[] $entities The entities.
     * @return positive-int The batch size.
     */
    public function batchSize(array $entities): int
    {
        $limit = count($entities) |> max(1, ?);

        foreach ($this->rules as $rule) {
            if ($rule instanceof BatchRuleInterface) {
                $limit = $rule->batchSize($entities) |> min($limit, ?);
            }
        }

        return $limit;
    }

    /**
     * Validates an entity.
     *
     * @param Entity $entity The Entity.
     *
     * @phpstan-param template-type<TModel, Model, 'TEntity'> $entity The Entity.
     *
     * @return bool Whether the validation was successful.
     */
    public function validate(Entity $entity): bool
    {
        $result = true;

        foreach ($this->rules as $rule) {
            if ($this->container->call($rule, ['entity' => $entity, 'model' => $this->model]) === false) {
                $result = false;
            }
        }

        return $result;
    }

    /**
     * Runs each rule across the batch in registration order.
     *
     * @internal
     *
     * @param array<int, Entity> $entities The entities.
     * @return array<int, Entity> The failed entities, keyed by input position.
     */
    public function validateMany(array $entities): array
    {
        $failed = [];

        foreach ($this->rules as $rule) {
            if ($rule instanceof BatchRuleInterface) {
                $failed += $rule->validateMany($entities, $this->model, $this->container->use(Lang::class));

                continue;
            }

            foreach ($entities as $i => $entity) {
                if ($this->container->call($rule, ['entity' => $entity, 'model' => $this->model]) === false) {
                    $failed[$i] = $entity;
                }
            }
        }

        return $failed;
    }
}
