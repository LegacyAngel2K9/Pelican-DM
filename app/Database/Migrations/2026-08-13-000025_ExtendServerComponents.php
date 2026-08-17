<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class ExtendServerComponents extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('server_components', [
            'installed' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0, 'after' => 'status'],
            'latest_version' => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true, 'after' => 'installed_version'],
            'version_checked_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'latest_version'],
            'auto_update' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0, 'after' => 'version_checked_at'],
            'auto_update_time' => ['type' => 'TIME', 'default' => '00:00:00', 'after' => 'auto_update'],
            'auto_update_timezone' => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => 'Europe/Oslo', 'after' => 'auto_update_time'],
            'service_status' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true, 'after' => 'auto_update_timezone'],
            'health_status' => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'unknown', 'after' => 'service_status'],
            'last_update_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'last_observed_at'],
            'last_error' => ['type' => 'TEXT', 'null' => true, 'after' => 'last_update_at'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('server_components', [
            'installed', 'latest_version', 'version_checked_at', 'auto_update', 'auto_update_time',
            'auto_update_timezone', 'service_status', 'health_status', 'last_update_at', 'last_error',
        ]);
    }
}
