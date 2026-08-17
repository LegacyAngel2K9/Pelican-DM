<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServers extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'name' => ['type' => 'VARCHAR', 'constraint' => 120],
            'host' => ['type' => 'VARCHAR', 'constraint' => 253],
            'ssh_port' => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'default' => 22],
            'ssh_credential_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'sudo_password_ciphertext' => ['type' => 'TEXT', 'null' => true],
            'ipv4' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'ipv6' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'cloudflare_account_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'timezone' => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => 'Europe/Oslo'],
            'notes' => ['type' => 'TEXT', 'null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'unprovisioned'],
            'is_enabled' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 1],
            'ssh_status' => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'unverified'],
            'last_ssh_check_at' => ['type' => 'DATETIME', 'null' => true],
            'preflight_status' => ['type' => 'VARCHAR', 'constraint' => 32, 'default' => 'not_run'],
            'last_preflight_at' => ['type' => 'DATETIME', 'null' => true],
            'detected_os' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'detected_os_version' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['user_id', 'name']);
        $this->forge->addKey(['user_id', 'status']);
        $this->forge->addKey(['ssh_credential_id']);
        $this->forge->addKey(['cloudflare_account_id']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('ssh_credential_id', 'ssh_credentials', 'id', 'RESTRICT', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_account_id', 'cloudflare_accounts', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('servers', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('servers', true);
    }
}
