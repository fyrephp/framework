<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
use Fyre\ORM\Relationship;
use Override;

/**
 * Links a fixed source to one type of polymorphic target on a shared junction.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 * @template TJunction of Model = Model
 *
 * @extends MorphToMany<TSource, TTarget, TJunction>
 */
class MorphedByMany extends MorphToMany
{
    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getBindingKey(): array|string
    {
        return Relationship::getBindingKey();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getForeignKey(): array|string
    {
        return Relationship::getForeignKey();
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getTargetForeignKey(): array|string
    {
        return $this->getInverse()->getForeignKey($this->targetForeignKey ?? null);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getTargetRelationship(): BelongsTo
    {
        return $this->targetRelationship ??= $this->getTarget()
            |> $this->getInverse()->getBindingKeyFor(...)
            |> $this->buildTargetRelationship(...);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function getMorphModel(): Model
    {
        return $this->getTarget();
    }
}
