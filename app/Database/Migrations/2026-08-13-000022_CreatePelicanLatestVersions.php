<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreatePelicanLatestVersions extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'component' => ['type' => 'VARCHAR', 'constraint' => 16],
            'release_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'version'    => ['type' => 'VARCHAR', 'constraint' => 191],
            'tag'        => ['type' => 'VARCHAR', 'constraint' => 191],
            'checked_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('component', true);
        $this->forge->addKey('release_id');
        $this->forge->addForeignKey('release_id', 'pelican_releases', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('pelican_latest_versions', true, ['ENGINE' => 'InnoDB']);
    }

    public function down(): void
    {
        $this->forge->dropTable('pelican_latest_versions', true);
    }
}
