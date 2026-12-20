<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin;

use Fyre\Console\CommandRunner;
use Fyre\Core\Engine;
use Fyre\Core\Lang;
use Fyre\Core\Plugin;
use Fyre\DB\Migration\MigrationRunner;
use Fyre\ORM\EntityLocator;
use Fyre\Utility\Path;
use Fyre\View\TemplateLocator;
use Override;

class BlogPlugin extends Plugin
{
    #[Override]
    protected string $path = __DIR__;

    #[Override]
    public function boot(Engine $app): void
    {
        $app
            ->singleton(Feed::class)
            ->afterResolving(
                CommandRunner::class,
                function(CommandRunner $commands): void {
                    $commands->addNamespace($this->getNamespace().'\Commands');
                }
            )
            ->afterResolving(
                EntityLocator::class,
                function(EntityLocator $entities): void {
                    $entities->addNamespace($this->getNamespace().'\Entities');
                }
            )
            ->afterResolving(
                MigrationRunner::class,
                function(MigrationRunner $runner): void {
                    $runner->addPluginNamespace($this->getName(), $this->getNamespace().'\Migrations');
                }
            )
            ->afterResolving(
                Lang::class,
                function(Lang $lang): void {
                    $lang->addPath(Path::join($this->getPath(), 'lang'), namespace: $this->getName());
                }
            )
            ->afterResolving(
                TemplateLocator::class,
                function(TemplateLocator $templates): void {
                    $templates->addPath(Path::join($this->getPath(), 'templates'), namespace: $this->getName());
                }
            );
    }
}
