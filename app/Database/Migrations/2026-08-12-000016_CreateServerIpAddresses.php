<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServerIpAddresses extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'family' => ['type' => 'VARCHAR', 'constraint' => 4],
            'address' => ['type' => 'VARCHAR', 'constraint' => 45],
            'prefix_length' => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true, 'null' => true],
            'interface_name' => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => ''],
            'scope' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'unknown'],
            'is_public' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'is_active' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 1],
            'first_seen_at' => ['type' => 'DATETIME'],
            'last_seen_at' => ['type' => 'DATETIME'],
            'removed_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['server_id', 'family', 'address', 'interface_name']);
        $this->forge->addKey(['user_id', 'is_active', 'family']);
        $this->forge->addKey(['server_id', 'is_active']);
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('server_ip_addresses', true, ['ENGINE' => 'InnoDB']);

        $now = gmdate('Y-m-d H:i:s');
        $this->db->query(
            "INSERT INTO server_ip_addresses
                (server_id, user_id, family, address, prefix_length, interface_name, scope, is_public, is_active, first_seen_at, last_seen_at, created_at, updated_at)
             SELECT id, user_id, 'ipv4', ipv4, 32, 'legacy', 'unknown', 0, 1, ?, ?, ?, ?
             FROM servers WHERE ipv4 IS NOT NULL AND ipv4 <> ''",
            [$now, $now, $now, $now],
        );
        $this->db->query(
            "INSERT INTO server_ip_addresses
                (server_id, user_id, family, address, prefix_length, interface_name, scope, is_public, is_active, first_seen_at, last_seen_at, created_at, updated_at)
             SELECT id, user_id, 'ipv6', ipv6, 128, 'legacy', 'unknown', 0, 1, ?, ?, ?, ?
             FROM servers WHERE ipv6 IS NOT NULL AND ipv6 <> ''",
            [$now, $now, $now, $now],
        );

        $this->forge->dropColumn('servers', ['ipv4', 'ipv6']);
    }

    public function down(): void
    {
        $this->forge->addColumn('servers', [
            'ipv4' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true, 'after' => 'sudo_password_ciphertext'],
            'ipv6' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true, 'after' => 'ipv4'],
        ]);

        $this->db->query(
            "UPDATE servers s SET ipv4 = (
                SELECT a.address FROM server_ip_addresses a
                WHERE a.server_id = s.id AND a.family = 'ipv4' AND a.is_active = 1
                ORDER BY a.is_public DESC, a.id ASC LIMIT 1
            )",
        );
        $this->db->query(
            "UPDATE servers s SET ipv6 = (
                SELECT a.address FROM server_ip_addresses a
                WHERE a.server_id = s.id AND a.family = 'ipv6' AND a.is_active = 1
                ORDER BY a.is_public DESC, a.id ASC LIMIT 1
            )",
        );

        $this->forge->dropTable('server_ip_addresses', true);
    }
}
