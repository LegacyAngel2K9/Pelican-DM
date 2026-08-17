<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateDnsAndSslOperations extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'cloudflare_account_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'cloudflare_zone_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'job_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'domain' => ['type' => 'VARCHAR', 'constraint' => 253],
            'status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'queued'],
            'proxied' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'verify_renewal' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'desired_records_json' => ['type' => 'TEXT'],
            'propagation_status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'pending'],
            'mutation_started_at' => ['type' => 'DATETIME', 'null' => true],
            'completed_at' => ['type' => 'DATETIME', 'null' => true],
            'last_error' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['server_id', 'status']);
        $this->forge->addKey(['user_id', 'created_at']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_account_id', 'cloudflare_accounts', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_zone_id', 'cloudflare_zones', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('job_id', 'provisioning_jobs', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('dns_operations', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'cloudflare_account_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'cloudflare_zone_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'dns_operation_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'remote_record_identifier' => ['type' => 'CHAR', 'constraint' => 32],
            'type' => ['type' => 'VARCHAR', 'constraint' => 8],
            'name' => ['type' => 'VARCHAR', 'constraint' => 253],
            'content' => ['type' => 'VARCHAR', 'constraint' => 255],
            'ttl' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true, 'default' => 1],
            'proxied' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'managed_by_app' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'remote_comment' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 24, 'default' => 'active'],
            'observed_at' => ['type' => 'DATETIME'],
            'propagated_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['cloudflare_account_id', 'remote_record_identifier']);
        $this->forge->addKey(['server_id', 'name', 'type']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_account_id', 'cloudflare_accounts', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('cloudflare_zone_id', 'cloudflare_zones', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('dns_operation_id', 'dns_operations', 'id', 'SET NULL', 'CASCADE');
        $this->forge->createTable('dns_records', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'user_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'server_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'domain' => ['type' => 'VARCHAR', 'constraint' => 253],
            'component' => ['type' => 'VARCHAR', 'constraint' => 16],
            'ssl_provider' => ['type' => 'VARCHAR', 'constraint' => 32],
            'certificate_issuer' => ['type' => 'VARCHAR', 'constraint' => 500],
            'certificate_subject' => ['type' => 'VARCHAR', 'constraint' => 500],
            'fingerprint_sha256' => ['type' => 'CHAR', 'constraint' => 64],
            'valid_from' => ['type' => 'DATETIME'],
            'certificate_expiry' => ['type' => 'DATETIME'],
            'auto_renew' => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'renewal_mechanism' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'status' => ['type' => 'VARCHAR', 'constraint' => 24],
            'last_checked_at' => ['type' => 'DATETIME'],
            'last_dry_run_at' => ['type' => 'DATETIME', 'null' => true],
            'last_error' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['server_id', 'domain', 'component']);
        $this->forge->addKey(['user_id', 'status', 'certificate_expiry']);
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('server_id', 'servers', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('ssl_certificates', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('ssl_certificates', true);
        $this->forge->dropTable('dns_records', true);
        $this->forge->dropTable('dns_operations', true);
    }
}
