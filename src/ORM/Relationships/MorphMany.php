<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Entity;
use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphTrait;
use Override;

/**
 * Defines a polymorphic has-many relationship.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 *
 * @extends HasMany<TSource, TTarget>
 */
class MorphMany extends HasMany
{
    use MorphTrait;

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function setChildKeys(Entity $parent, array $children): void
    {
        $this->checkChildren($parent, $children);

        parent::setChildKeys($parent, $children);
    }
}
