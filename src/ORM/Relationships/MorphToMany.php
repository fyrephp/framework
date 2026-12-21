<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
use Fyre\ORM\Relationships\Traits\MorphJunctionTrait;
use Override;

/**
 * Links a polymorphic source to fixed targets through a shared junction.
 *
 * @template TSource of Model = Model
 * @template TTarget of Model = Model
 * @template TJunction of Model = Model
 *
 * @extends ManyToMany<TSource, TTarget, TJunction>
 */
class MorphToMany extends ManyToMany
{
    /** @use MorphJunctionTrait<TTarget, TJunction> */
    use MorphJunctionTrait;

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getBindingKey(): array|string
    {
        return $this->getInverse()->getBindingKeyFor($this->source);
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getForeignKey(): array|string
    {
        return $this->getInverse()->getForeignKey();
    }

    /**
     * Returns the inverse relationship on the junction.
     *
     * @return MorphTo The inverse relationship.
     */
    public function getInverse(): MorphTo
    {
        $inverse = $this->getJunction() |> MorphTo::inverse(?, $this->inverse);
        $inverse->validateKeys($this->source, $this->foreignKey ?? null, $this->bindingKey ?? null);

        return $inverse;
    }

    /**
     * {@inheritDoc}
     */
    #[Override]
    public function getTargetRelationship(): BelongsTo
    {
        if ($this->getJunction()->hasRelationship($this->name)) {
            return parent::getTargetRelationship();
        }

        return $this->targetRelationship ??= $this->buildTargetRelationship();
    }

    /**
     * Returns the model whose key and type the junction stores.
     *
     * @return Model The polymorphic end of the relationship.
     */
    protected function getMorphModel(): Model
    {
        return $this->getSource();
    }
}
