<?php
declare(strict_types=1);

namespace Tests\Mock\Forum;

use Fyre\Core\Engine;
use Fyre\Core\Plugin;
use Fyre\DB\Migration\MigrationRunner;
use Override;

class ForumPlugin extends Plugin
{
    #[Override]
    public function boot(Engine $app): void
    {
        $app->afterResolving(MigrationRunner::class, function(MigrationRunner $runner): void {
            $runner->addPluginNamespace($this->getName(), $this->getNamespace().'\Migrations');
        });
    }
}
