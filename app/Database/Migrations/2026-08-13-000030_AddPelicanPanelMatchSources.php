<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddPelicanPanelMatchSources extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('pelican_panels', [
            'matched_server_source' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'default'    => 'none',
                'after'      => 'matched_server_id',
            ],
        ]);
        $this->forge->addColumn('pelican_panel_nodes', [
            'match_source' => [
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'default'    => 'none',
                'after'      => 'matched_server_id',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('pelican_panel_nodes', 'match_source');
        $this->forge->dropColumn('pelican_panels', 'matched_server_source');
    }
}
