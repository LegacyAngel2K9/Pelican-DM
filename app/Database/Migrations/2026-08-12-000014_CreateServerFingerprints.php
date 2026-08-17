<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServerFingerprints extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'algorithm' => ['type' => 'VARCHAR', 'constraint' => 80],
            'fingerprint_sha256' => ['type' => 'VARCHAR', 'constraint' => 100],
            'public_key' => ['type' => 'TEXT'],
            'status' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'trusted'],
            'trusted_by_user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'trusted_at' => ['type' => 'DATETIME'],
            'last_seen_at' => ['type' => 'DATETIME', 'null' => true],
            'revoked_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(['server_id', 'status']);
        $this->forge->addKey(['fingerprint_sha256']);
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('trusted_by_user_id', 'users', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('server_fingerprints', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('server_fingerprints', true);
    }
}
