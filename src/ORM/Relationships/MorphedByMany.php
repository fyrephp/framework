<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphJunctionTrait;
use Override;

/**
 * Links a fixed source to one type of polymorphic target on a shared junction.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 * @template TJunction of Model = Model
 *
 * @extends ManyToMany<TSource, TTarget, TJunction>
 */
class MorphedByMany extends ManyToMany
{
    /** @use MorphJunctionTrait<TTarget, TJunction> */
    use MorphJunctionTrait;

    /**
     * Returns the inverse relationship on the junction.
     *
     * @return MorphTo The inverse relationship.
     */
    public function getInverse(): MorphTo
    {
        $inverse = $this->getJunction() |> MorphTo::inverse(?, $this->inverse);
        $inverse->validateKeys($this->getTarget(), $this->targetForeignKey ?? null);

        return $inverse;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getTargetForeignKey(): array|string
    {
        return $this->getInverse()->getForeignKey();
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
     * Returns the model whose key and type the junction stores.
     *
     * @return Model The polymorphic end of the relationship.
     */
    protected function getMorphModel(): Model
    {
        return $this->getTarget();
    }
}
