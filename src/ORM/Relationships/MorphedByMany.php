<?php
declare(strict_types=1);

namespace Fyre\ORM\Relationships;

use Fyre\ORM\Model;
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
    #[Override]
    protected const REVERSED = true;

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
        if ($this->targetRelationship) {
            return $this->targetRelationship;
        }

        $junction = $this->getJunction();
        $target = $this->getTarget();

        $relationship = $junction->belongsTo($this->name, [
            'classAlias' => $target->getClassAlias(),
            'foreignKey' => $this->getTargetForeignKey(),
            'bindingKey' => $this->getInverse()->getBindingKeyFor($target),
        ]);

        return $this->targetRelationship = $relationship;
    }
}
