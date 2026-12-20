<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin;

use Fyre\Core\Engine;
use Fyre\Core\Plugin;
use Override;
use RuntimeException;

class FailedPlugin extends Plugin
{
    #[Override]
    public function boot(Engine $app): void
    {
        throw new RuntimeException('Plugin boot failed.');
    }
}
