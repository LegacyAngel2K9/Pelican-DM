<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddServerDeploymentRole extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('servers', [
            'deployment_role' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'default'    => 'unassigned',
                'after'      => 'notes',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('servers', 'deployment_role');
    }
}
