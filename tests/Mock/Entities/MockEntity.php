<?php
declare(strict_types=1);

namespace Tests\Mock\Entities;

use Fyre\ORM\Entity;

use function floor;
use function number_format;

/**
 * @property string $decimal
 * @property string $full_name
 * @property float $number
 * @property float $integer
 */
class MockEntity extends Entity
{
    protected function _getDecimal(float $value): string
    {
        return number_format($value, 2);
    }

    protected function _getFullName(): string
    {
        return $this->get('first_name').' '.$this->get('last_name');
    }

    protected function _getNumber(): float
    {
        return $this->get('integer');
    }

    protected function _setInteger(float $value): float
    {
        return floor($value);
    }
}
