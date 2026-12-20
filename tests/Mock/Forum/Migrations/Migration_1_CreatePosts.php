<?php
declare(strict_types=1);

namespace Tests\Mock\Forum\Migrations;

use Fyre\DB\Migration\Migration;

class Migration_1_CreatePosts extends Migration
{
    public function down(): void
    {
        $this->forge->dropTable('forum_posts');
    }

    public function up(): void
    {
        $this->forge->createTable('forum_posts', [
            'title' => [],
        ]);
    }
}
