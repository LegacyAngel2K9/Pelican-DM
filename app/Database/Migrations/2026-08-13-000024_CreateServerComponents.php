<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServerComponents extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                 => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'server_id'          => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'user_id'            => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'component'          => ['type' => 'VARCHAR', 'constraint' => 16],
            'status'             => ['type' => 'VARCHAR', 'constraint' => 32],
            'target_version'     => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'installed_version'  => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'installation_path'  => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
            'public_url'         => ['type' => 'VARCHAR', 'constraint' => 2048, 'null' => true],
            'installer_ready_at' => ['type' => 'DATETIME', 'null' => true],
            'last_observed_at'   => ['type' => 'DATETIME', 'null' => true],
            'metadata_json'      => ['type' => 'MEDIUMTEXT', 'null' => true],
            'created_at'         => ['type' => 'DATETIME'],
            'updated_at'         => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['server_id', 'component']);
        $this->forge->addKey(['user_id', 'component', 'status']);
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('server_components', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('server_components', true);
    }
}
