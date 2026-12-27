<?php
declare(strict_types=1);

namespace Tests\Mock\Core\Container;

class DefaultService
{
    public function __construct(
        public object $item = new Item()
    ) {}
}
