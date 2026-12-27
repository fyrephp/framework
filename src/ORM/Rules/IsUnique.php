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

    #[Override]
    public function __invoke(Entity $entity, Model $model, Lang $lang): bool
    {
        if ($this->fields === []) {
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

    #[Override]
    public function batchSize(array $entities): int
    {
        if ($this->callback || $this->fields === []) {
            return 1;
        }

        foreach ($entities as $entity) {
            if (!$entity->isNew() || !array_all($this->fields, $entity->isDirty(...))) {
                return 1;
            }
        }

        return CandidateQuery::maxRows($this->fields);
    }

    #[Override]
    public function validateMany(array $entities, Model $model, Lang $lang): array
    {
        $candidates = [];

        foreach ($entities as $i => $entity) {
            $values = $entity->extract($this->fields);

            if (!$this->allowsNull($model, $values)) {
                $candidates[$i] = $model->toDatabaseSchema($values);
            }
        }

        $lookup = new CandidateQuery($model, $this->fields, Model::WRITE);
        $matched = $lookup->matches($candidates, includeDuplicates: true);
        $failed = array_intersect_key($entities, $matched);

        foreach ($failed as $entity) {
            $this->setErrors($entity, $lang);
        }

        return $failed;
    }

    /**
     * Checks whether a nullable field exempts the row from the rule.
     *
     * @param array<string, mixed> $values The field values.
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
     * Records the uniqueness error on each field.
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
