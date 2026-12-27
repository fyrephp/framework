<?php
declare(strict_types=1);

namespace Fyre\ORM\Rules;

use Closure;
use Fyre\Core\Lang;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Queries\SelectQuery;
use Override;

use function array_all;
use function array_any;
use function array_intersect_key;
use function implode;

/**
 * Checks that a combination of field values is unique.
 */
class IsUnique implements BatchRuleInterface
{
    /**
     * Constructs an IsUnique rule.
     *
     * @param string[] $fields The fields.
     * @param bool $allowMultipleNulls Whether to allow multiple null values.
     * @param (Closure(SelectQuery): SelectQuery)|null $callback The query callback.
     * @param string|null $message The validation message.
     */
    public function __construct(
        protected array $fields,
        protected bool $allowMultipleNulls = true,
        protected Closure|null $callback = null,
        protected string|null $message = null
    ) {}

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function __invoke(Entity $entity, Model $model, Lang $lang): bool
    {
        if ($this->fields === [] || (!$this->callback && !$this->hasChanges($entity))) {
            return true;
        }

        $values = $entity->extract($this->fields);

        if ($this->allowsNull($model, $values)) {
            return true;
        }

        $lookup = new CandidateQuery($model, $this->fields, Model::WRITE);
        $exclude = $entity->isNew() ? null : $entity;

        if (!$lookup->exists($values, $this->callback, $exclude)) {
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
        if ($this->callback || $this->fields === []) {
            return 1;
        }

        foreach ($entities as $entity) {
            if (!$this->hasChanges($entity)) {
                continue;
            }

            if (!$entity->isNew() || !array_all($this->fields, $entity->isDirty(...))) {
                return 1;
            }
        }

        return CandidateQuery::maxRows($this->fields);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function validateMany(array $entities, Model $model, Lang $lang): array
    {
        $candidates = [];
        $failed = [];

        foreach ($entities as $i => $entity) {
            if (!$this->hasChanges($entity)) {
                continue;
            }

            $values = $entity->extract($this->fields);

            if ($this->allowsNull($model, $values)) {
                continue;
            }

            $lookup ??= new CandidateQuery($model, $this->fields, Model::WRITE);

            // A listener may have dirtied a key after batching. Exclude the entity's
            // own row, but compare a new value with the other inputs in this batch.
            if (!$entity->isNew() && $lookup->exists($values)) {
                if ($lookup->exists($values, exclude: $entity)) {
                    $failed[$i] = $entity;
                }

                continue;
            }

            $candidates[$i] = $model->toDatabaseSchema($values);
        }

        if (isset($lookup) && $candidates !== []) {
            $failed += $lookup->matches($candidates, includeDuplicates: true)
                |> array_intersect_key($entities, ?);
        }

        foreach ($failed as $entity) {
            $this->setErrors($entity, $lang);
        }

        return $failed;
    }

    /**
     * Checks whether a nullable field exempts the row from the rule.
     *
     * @param Model $model The source model.
     * @param array<string, mixed> $values The field values.
     * @return bool Whether to skip the uniqueness check.
     */
    protected function allowsNull(Model $model, array $values): bool
    {
        if (!$this->allowMultipleNulls) {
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
     * Checks whether the entity is new or any unique field is dirty.
     *
     * @param Entity $entity The entity being validated.
     * @return bool Whether the entity is new or a unique field is dirty.
     */
    protected function hasChanges(Entity $entity): bool
    {
        return $entity->isNew() || array_any($this->fields, $entity->isDirty(...));
    }

    /**
     * Records the uniqueness error on each field.
     *
     * @param Entity $entity The entity being validated.
     * @param Lang $lang The language service.
     */
    protected function setErrors(Entity $entity, Lang $lang): void
    {
        $message = $this->message ?? $lang->get('RuleSet.isUnique', [
            'fields' => implode(', ', $this->fields),
        ]) ?? 'invalid';

        foreach ($this->fields as $field) {
            $entity->setError($field, $message);
        }
    }
}
