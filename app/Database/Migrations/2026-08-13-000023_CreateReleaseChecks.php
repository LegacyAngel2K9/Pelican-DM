<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateReleaseChecks extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'component'            => ['type' => 'VARCHAR', 'constraint' => 16],
            'status'               => ['type' => 'VARCHAR', 'constraint' => 24],
            'http_status'          => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true, 'null' => true],
            'etag'                 => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'rate_limit_limit'     => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'null' => true],
            'rate_limit_remaining' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'null' => true],
            'rate_limit_reset_at'  => ['type' => 'DATETIME', 'null' => true],
            'retry_after_at'       => ['type' => 'DATETIME', 'null' => true],
            'release_count'        => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 0],
            'error_message'        => ['type' => 'TEXT', 'null' => true],
            'checked_at'           => ['type' => 'DATETIME'],
            'created_at'           => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['component', 'checked_at']);
        $this->forge->addKey(['status', 'retry_after_at']);
        $this->forge->createTable('release_checks', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('release_checks', true);
    }
}
