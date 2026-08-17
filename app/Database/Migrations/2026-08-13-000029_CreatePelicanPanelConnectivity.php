<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePelicanPanelConnectivity extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('pelican_panels', [
            'tls_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'default'    => 'unknown',
                'after'      => 'connection_status',
            ],
            'permissions_json' => [
                'type' => 'TEXT',
                'null' => true,
                'after' => 'observed_version',
            ],
            'matched_server_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
                'after'      => 'permissions_json',
            ],
        ]);

        $this->forge->addField([
            'id'                 => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'pelican_panel_id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'user_id'            => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'remote_node_id'     => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'uuid'               => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'name'               => ['type' => 'VARCHAR', 'constraint' => 191],
            'fqdn'               => ['type' => 'VARCHAR', 'constraint' => 253],
            'scheme'             => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true],
            'behind_proxy'       => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'maintenance_mode'   => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'daemon_listen_port' => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'daemon_sftp_port'   => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'memory_mb'          => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'disk_mb'            => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'cpu_percent'        => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'null' => true],
            'matched_server_id'  => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'observed_at'        => ['type' => 'DATETIME'],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['pelican_panel_id', 'remote_node_id']);
        $this->forge->addKey(['user_id', 'matched_server_id']);
        $this->forge->addForeignKey('pelican_panel_id', 'pelican_panels', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('matched_server_id', 'servers', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('pelican_panel_nodes', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('pelican_panel_nodes', true);
        $this->forge->dropColumn('pelican_panels', ['tls_status', 'permissions_json', 'matched_server_id']);
    }
}
