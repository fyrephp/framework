<?php
declare(strict_types=1);

namespace Fyre\ORM\Rules;

use Closure;
use Fyre\Core\Lang;
use Fyre\ORM\Entity;
use Fyre\ORM\Exceptions\OrmException;
use Fyre\ORM\Model;
use Fyre\ORM\Queries\SelectQuery;
use Fyre\ORM\Relationship;
use Fyre\ORM\Relationships\BelongsTo;
use Fyre\ORM\Relationships\MorphTo;
use Override;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_intersect_key;
use function count;
use function implode;
use function is_scalar;
use function max;
use function sprintf;

/**
 * Checks that related records exist.
 */
class ExistsIn implements BatchRuleInterface
{
    /**
     * Constructs an ExistsIn rule.
     *
     * @param string[] $fields The fields.
     * @param string $name The relationship name.
     * @param bool|null $allowNullableNulls Whether to allow nullable null values.
     * @param string[]|null $targetFields The target fields.
     * @param (Closure(SelectQuery): SelectQuery)|null $callback The query callback.
     * @param string|null $message The validation message.
     */
    public function __construct(
        protected array $fields,
        protected string $name,
        protected bool|null $allowNullableNulls = null,
        protected array|null $targetFields = null,
        protected Closure|null $callback = null,
        protected string|null $message = null
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function __invoke(Entity $entity, Model $model, Lang $lang): bool
    {
        $relationship = $model->getRelationship($this->name);
        $values = $this->referenceValues($entity, $model, $relationship);

        if ($values === null || !$relationship || $this->exists($entity, $relationship, $values)) {
            return true;
        }

        $this->setErrors($entity, $lang);

        return false;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function batchSize(array $entities): int
    {
        // Reference lookups can be split independently of the writes.
        return count($entities) |> max(1, ?);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function validateMany(array $entities, Model $model, Lang $lang): array
    {
        $relationship = $model->getRelationship($this->name);
        $canBatch = !$this->callback && !($relationship instanceof MorphTo);
        $references = [];
        $failed = [];

        foreach ($entities as $i => $entity) {
            $values = $this->referenceValues($entity, $model, $relationship);

            if ($values === null || !$relationship) {
                continue;
            }

            $scalar = array_all($values, static fn(mixed $value): bool => $value === null || is_scalar($value));

            if ($canBatch && $scalar) {
                $references[$i] = $values;
            } else if (!$this->exists($entity, $relationship, $values)) {
                $failed[$i] = $entity;
            }
        }

        if ($references !== [] && $relationship) {
            $matched = $this->lookup($relationship)->matches($references);
            $failed += array_diff_key($references, $matched)
                |> array_intersect_key($entities, ?);
        }

        foreach ($failed as $entity) {
            $this->setErrors($entity, $lang);
        }

        return $failed;
    }

    /**
     * Checks whether a null reference can skip the lookup.
     *
     * @param Entity $entity The entity being validated.
     * @param Model $model The source model.
     * @param Relationship $relationship The relationship.
     * @param array<string, mixed> $values The field values.
     * @return bool Whether to skip the reference check.
     */
    protected function allowsNull(Entity $entity, Model $model, Relationship $relationship, array $values): bool
    {
        if ($relationship instanceof MorphTo) {
            return $this->allowNullableNulls !== false && $relationship->isDetached($entity);
        }

        $allowNulls = $this->allowNullableNulls ?? array_all(
            $values,
            static fn(mixed $value): bool => $value === null
        );

        if (!$allowNulls) {
            return false;
        }

        foreach ($values as $field => $value) {
            if ($value === null && $model->getSchema()->column($field)->isNullable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks a single reference using the target's comparison rules.
     *
     * @param Entity $entity The entity being validated.
     * @param Relationship $relationship The relationship.
     * @param array<string, mixed> $values The field values.
     * @return bool Whether the referenced row exists.
     */
    protected function exists(Entity $entity, Relationship $relationship, array $values): bool
    {
        if ($relationship instanceof MorphTo) {
            $target = $relationship->getReferenceTarget($entity);

            if (!$target) {
                return false;
            }

            $fields = $this->targetFields ?? (array) $relationship->getBindingKeyFor($target);
            $lookup = new CandidateQuery($target, $fields, Model::WRITE);
        } else {
            $lookup = $this->lookup($relationship);
        }

        return $lookup->exists($values, $this->callback);
    }

    /**
     * Builds a lookup for a fixed relationship target.
     *
     * @param Relationship $relationship The relationship.
     * @return CandidateQuery The query for the target model.
     */
    protected function lookup(Relationship $relationship): CandidateQuery
    {
        $target = $relationship->getTarget();
        $fields = $this->targetFields;

        if (
            $fields === null &&
            $relationship instanceof BelongsTo &&
            $this->fields === (array) $relationship->getForeignKey()
        ) {
            $fields = (array) $relationship->getBindingKey();
        }

        return new CandidateQuery($target, $fields ?? $target->getPrimaryKey());
    }

    /**
     * Returns the reference values, or null if the check can be skipped.
     *
     * @param Entity $entity The entity being validated.
     * @param Model $model The source model.
     * @param Relationship|null $relationship The relationship.
     * @return array<string, mixed>|null The reference values, or null to skip the check.
     *
     * @throws OrmException If the relationship is missing.
     */
    protected function referenceValues(Entity $entity, Model $model, Relationship|null $relationship): array|null
    {
        if ($this->fields === []) {
            return null;
        }

        $fields = $this->fields;

        if ($relationship instanceof MorphTo) {
            $fields[] = $relationship->getTypeField();
        }

        if (!array_any($fields, $entity->isDirty(...))) {
            return null;
        }

        if (!$relationship) {
            throw new OrmException(sprintf(
                'Model `%s` does not have a relationship to `%s`.',
                $model->getAlias(),
                $this->name
            ));
        }

        $values = $entity->extract($this->fields);

        if ($this->allowsNull($entity, $model, $relationship, $values)) {
            return null;
        }

        return $values;
    }

    /**
     * Records the reference error on each field.
     *
     * @param Entity $entity The entity being validated.
     * @param Lang $lang The language service.
     */
    protected function setErrors(Entity $entity, Lang $lang): void
    {
        $message = $this->message ?? $lang->get('RuleSet.existsIn', [
            'fields' => implode(', ', $this->fields),
            'alias' => $this->name,
        ]) ?? 'invalid';

        foreach ($this->fields as $field) {
            $entity->setError($field, $message);
        }
    }
}
