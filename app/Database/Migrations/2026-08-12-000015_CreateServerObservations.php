<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateServerObservations extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'run_id' => ['type' => 'CHAR', 'constraint' => 36],
            'category' => ['type' => 'VARCHAR', 'constraint' => 64],
            'observation_key' => ['type' => 'VARCHAR', 'constraint' => 100],
            'value_json' => ['type' => 'MEDIUMTEXT'],
            'observed_at' => ['type' => 'DATETIME'],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(['server_id', 'run_id']);
        $this->forge->addKey(['user_id', 'observed_at']);
        $this->forge->addKey(['server_id', 'category', 'observation_key']);
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('server_observations', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('server_observations', true);
    }
}
