<?php
declare(strict_types=1);

namespace Fyre\DB\Queries\Traits;

use BadMethodCallException;
use Fyre\DB\DbFeature;
use Fyre\DB\Queries\DeleteQuery;
use Fyre\DB\Query;
use InvalidArgumentException;

use function array_all;
use function is_string;

/**
 * Adds RETURNING clause support to queries.
 *
 * @internal
 *
 * @phpstan-require-extends Query
 */
trait ReturningTrait
{
    /**
     * @var string[]
     */
    protected array $returning = [];

    /**
     * Returns the RETURNING fields.
     *
     * @return string[] The selected columns.
     */
    public function getReturning(): array
    {
        return $this->returning;
    }

    /**
     * Sets the RETURNING fields.
     *
     * @param string|string[] $fields The column names, or * for all columns.
     * @return static The Query instance.
     *
     * @throws BadMethodCallException If the connection does not support RETURNING.
     * @throws InvalidArgumentException If the fields are not valid.
     */
    public function returning(array|string $fields = '*'): static
    {
        $feature = $this instanceof DeleteQuery ? DbFeature::DeleteReturning : DbFeature::InsertReturning;

        if (!$this->connection->supports($feature)) {
            throw new BadMethodCallException('This connection does not support RETURNING for this query.');
        }

        $fields = (array) $fields;
        $validFields = array_all(
            $fields,
            static fn(mixed $field): bool => is_string($field) && $field !== ''
        );

        if ($fields === [] || !$validFields) {
            throw new InvalidArgumentException('RETURNING fields must be non-empty column names.');
        }

        $this->returning = $fields;
        $this->dirty();

        return $this;
    }
}
