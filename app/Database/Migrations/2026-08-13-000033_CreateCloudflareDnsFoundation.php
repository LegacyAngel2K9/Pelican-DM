<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateCloudflareDnsFoundation extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('cloudflare_accounts', [
            'token_identifier' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true, 'after' => 'api_token_ciphertext'],
            'token_status' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true, 'after' => 'token_identifier'],
            'token_expires_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'token_status'],
            'accessible_zone_count' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 0, 'after' => 'token_expires_at'],
            'dns_write_status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'untested', 'after' => 'accessible_zone_count'],
        ]);

        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'cloudflare_account_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'zone_identifier' => ['type' => 'CHAR', 'constraint' => 32],
            'account_identifier' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
            'name' => ['type' => 'VARCHAR', 'constraint' => 253],
            'status' => ['type' => 'VARCHAR', 'constraint' => 24],
            'paused' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'dns_write_status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'untested'],
            'is_active' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 1],
            'observed_at' => ['type' => 'DATETIME'],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['cloudflare_account_id', 'zone_identifier']);
        $this->forge->addKey(['user_id', 'name', 'is_active']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_account_id', 'cloudflare_accounts', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('cloudflare_zones', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('cloudflare_zones', true);
        $this->forge->dropColumn('cloudflare_accounts', [
            'token_identifier', 'token_status', 'token_expires_at', 'accessible_zone_count', 'dns_write_status',
        ]);
    }
}
