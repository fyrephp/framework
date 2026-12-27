<?php
declare(strict_types=1);

namespace Fyre\ORM\Rules;

use Fyre\Core\Lang;
use Fyre\ORM\Entity;
use Fyre\ORM\Model;

/**
 * An integrity rule that can check several entities together.
 */
interface BatchRuleInterface
{
    /**
     * Checks one entity and records any errors on it.
     *
     * @param Entity $entity The entity being validated.
     * @param Model $model The source model.
     * @param Lang $lang The language service.
     * @return bool Whether the entity passed the rule.
     */
    public function __invoke(Entity $entity, Model $model, Lang $lang): bool;

    /**
     * Returns the maximum group size, or one when saves must run in order.
     *
     * @param Entity[] $entities The entities.
     * @return positive-int The batch size.
     */
    public function batchSize(array $entities): int;

    /**
     * Checks a group and records errors on the failed entities.
     *
     * @param array<int, Entity> $entities The entities.
     * @param Model $model The source model.
     * @param Lang $lang The language service.
     * @return array<int, Entity> The failed entities keyed by input position.
     */
    public function validateMany(array $entities, Model $model, Lang $lang): array;
}
