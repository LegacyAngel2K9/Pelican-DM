<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePelicanWingsOperations extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id'               => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id'             => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'node_deployment_id'    => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'job_id'                => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'target_release_id'     => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'operation'             => ['type' => 'VARCHAR', 'constraint' => 16],
            'status'                => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'queued'],
            'target_tag'            => ['type' => 'VARCHAR', 'constraint' => 191],
            'target_version'        => ['type' => 'VARCHAR', 'constraint' => 191],
            'architecture'          => ['type' => 'VARCHAR', 'constraint' => 16],
            'acme_email'            => ['type' => 'VARCHAR', 'constraint' => 254, 'null' => true],
            'binary_backup_path'    => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
            'mutation_started_at'   => ['type' => 'DATETIME', 'null' => true],
            'completed_at'          => ['type' => 'DATETIME', 'null' => true],
            'last_error'            => ['type' => 'TEXT', 'null' => true],
            'created_at'            => ['type' => 'DATETIME', 'null' => true],
            'updated_at'            => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['user_id', 'server_id', 'status']);
        $this->forge->addKey('node_deployment_id');
        $this->forge->addKey('job_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('node_deployment_id', 'pelican_node_deployments', 'id', 'SET NULL', 'CASCADE');
        $this->forge->addForeignKey('job_id', 'provisioning_jobs', 'id', 'SET NULL', 'CASCADE');
        $this->forge->addForeignKey('target_release_id', 'pelican_releases', 'id', 'RESTRICT', 'CASCADE');
        $this->forge->createTable('pelican_wings_operations', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('pelican_wings_operations', true);
    }
}
