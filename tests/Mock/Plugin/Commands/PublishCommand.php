<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin\Commands;

use Fyre\Console\Command;
use Override;

class PublishCommand extends Command
{
    #[Override]
    protected readonly string|null $alias = 'blog:publish';

    public function run(): void {}
}
