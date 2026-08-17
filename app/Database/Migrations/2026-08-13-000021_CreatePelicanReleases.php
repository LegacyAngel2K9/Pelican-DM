<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePelicanReleases extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'component'         => ['type' => 'VARCHAR', 'constraint' => 16],
            'github_release_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'tag'               => ['type' => 'VARCHAR', 'constraint' => 191],
            'version'           => ['type' => 'VARCHAR', 'constraint' => 191],
            'name'              => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'html_url'          => ['type' => 'VARCHAR', 'constraint' => 2048],
            'is_prerelease'     => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'is_draft'          => ['type' => 'TINYINT', 'constraint' => 1, 'unsigned' => true, 'default' => 0],
            'published_at'      => ['type' => 'DATETIME'],
            'discovered_at'     => ['type' => 'DATETIME'],
            'raw_metadata'      => ['type' => 'MEDIUMTEXT'],
            'created_at'        => ['type' => 'DATETIME'],
            'updated_at'        => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['component', 'github_release_id']);
        $this->forge->addKey(['component', 'published_at']);
        $this->forge->createTable('pelican_releases', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('pelican_releases', true);
    }
}
