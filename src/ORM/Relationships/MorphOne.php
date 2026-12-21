<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphTrait;
use Override;

/**
 * Defines a polymorphic has-one relationship.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 *
 * @extends HasOne<TSource, TTarget>
 */
class MorphOne extends HasOne
{
    use MorphTrait;

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function setForeignKeyValues(Entity $parent, Entity $child): void
    {
        $this->checkChildren($parent, [$child]);

        parent::setForeignKeyValues($parent, $child);
    }
}
