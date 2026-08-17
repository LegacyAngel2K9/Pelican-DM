<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddPanelAppKeyBackup extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('server_components', [
            'app_key_ciphertext' => [
                'type'  => 'MEDIUMTEXT',
                'null'  => true,
                'after' => 'metadata_json',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('server_components', 'app_key_ciphertext');
    }
}
