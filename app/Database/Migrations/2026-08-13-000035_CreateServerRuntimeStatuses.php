<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServerRuntimeStatuses extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'server_id'             => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'user_id'               => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'overall_health'        => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'ssh_health'            => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'panel_health'          => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'panel_http_status'     => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'wings_health'          => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'wings_http_status'     => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'docker_installed'      => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'docker_version'        => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'docker_service_status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'unknown'],
            'docker_engine_status'  => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'unknown'],
            'docker_health'         => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'ssl_earliest_expiry'   => ['type' => 'DATETIME', 'null' => true],
            'ssl_health'            => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'memory_total_bytes'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'memory_used_bytes'     => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'memory_usage_percent'  => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'memory_health'         => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'disk_total_bytes'      => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'disk_used_bytes'       => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'disk_usage_percent'    => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'disk_mount_point'      => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
            'disk_health'           => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'unknown'],
            'observed_at'           => ['type' => 'DATETIME', 'null' => true],
            'last_error'            => ['type' => 'TEXT', 'null' => true],
            'created_at'            => ['type' => 'DATETIME'],
            'updated_at'            => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('server_id');
        $this->forge->addKey(['user_id', 'overall_health']);
        $this->forge->addKey(['overall_health', 'observed_at']);
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('server_runtime_statuses', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('server_runtime_statuses', true);
    }
}
