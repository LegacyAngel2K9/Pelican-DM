<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateComponentUpdateHistories extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id'               => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id'             => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'job_id'                => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'component'             => ['type' => 'VARCHAR', 'constraint' => 16],
            'old_version'           => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'target_version'        => ['type' => 'VARCHAR', 'constraint' => 191],
            'final_detected_version'=> ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'trigger_type'          => ['type' => 'VARCHAR', 'constraint' => 24],
            'status'                => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'queued'],
            'backup_path'           => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
            'started_at'            => ['type' => 'DATETIME', 'null' => true],
            'finished_at'           => ['type' => 'DATETIME', 'null' => true],
            'last_error'            => ['type' => 'TEXT', 'null' => true],
            'created_at'            => ['type' => 'DATETIME'],
            'updated_at'            => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('job_id');
        $this->forge->addKey(['server_id', 'created_at']);
        $this->forge->addKey(['user_id', 'component', 'status']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('job_id', 'provisioning_jobs', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('component_update_histories', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('component_update_histories', true);
    }
}
