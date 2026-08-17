<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePelicanNodeDeployments extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                       => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id'                  => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id'                => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'pelican_panel_id'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'job_id'                   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'remote_node_id'           => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'remote_node_uuid'         => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'status'                   => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'queued'],
            'display_name'             => ['type' => 'VARCHAR', 'constraint' => 100],
            'fqdn'                     => ['type' => 'VARCHAR', 'constraint' => 253],
            'scheme'                   => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => 'https'],
            'behind_proxy'             => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'daemon_listen_port'       => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'default' => 8080],
            'daemon_sftp_port'         => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'default' => 2022],
            'daemon_base'              => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => '/var/lib/pelican/volumes'],
            'upload_size_mb'           => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 256],
            'memory_total_bytes'       => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'memory_limit_mb'          => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'memory_overallocate'      => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'disk_total_bytes'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'disk_limit_mb'            => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'disk_overallocate'        => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'cpu_limit'                => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 0],
            'disk_filesystem'          => ['type' => 'VARCHAR', 'constraint' => 255],
            'disk_mount_point'         => ['type' => 'VARCHAR', 'constraint' => 512],
            'preflight_run_id'         => ['type' => 'CHAR', 'constraint' => 36],
            'preflight_observed_at'    => ['type' => 'DATETIME'],
            'wings_config_ciphertext'  => ['type' => 'MEDIUMTEXT', 'null' => true],
            'configuration_retrieved_at' => ['type' => 'DATETIME', 'null' => true],
            'last_error'               => ['type' => 'TEXT', 'null' => true],
            'created_at'               => ['type' => 'DATETIME', 'null' => true],
            'updated_at'               => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['user_id', 'server_id', 'status']);
        $this->forge->addKey(['pelican_panel_id', 'remote_node_id']);
        $this->forge->addKey('job_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('pelican_panel_id', 'pelican_panels', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('job_id', 'provisioning_jobs', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('pelican_node_deployments', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('pelican_node_deployments', true);
    }
}
