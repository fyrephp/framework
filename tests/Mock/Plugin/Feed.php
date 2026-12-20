<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin;

class Feed
{
    public function render(): string
    {
        return 'Blog feed';
    }
}
