<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin;

use Fyre\Core\Plugin;
use Override;

class DuplicatePlugin extends Plugin
{
    #[Override]
    protected string $name = 'Blog';
}
