<?php
declare(strict_types=1);

namespace Tests\Mock\Seeders;

use Fyre\DB\Seed\Seeder;
use Fyre\DB\Seed\SeederRunner;
use Override;

class RecursiveSeeder extends Seeder
{
    public function __construct(
        protected SeederRunner $seeders
    ) {}

    #[Override]
    public function run(): void
    {
        $this->seeders->run('Recursive');
    }
}
