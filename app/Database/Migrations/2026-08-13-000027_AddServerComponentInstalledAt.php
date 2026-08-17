<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddServerComponentInstalledAt extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('server_components', [
            'installed_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'public_url'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('server_components', 'installed_at');
    }
}
