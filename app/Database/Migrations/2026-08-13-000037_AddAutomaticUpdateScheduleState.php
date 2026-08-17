<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddAutomaticUpdateScheduleState extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('server_components', [
            'auto_update_last_local_date' => [
                'type' => 'DATE', 'null' => true, 'after' => 'auto_update_timezone',
            ],
            'auto_update_next_at' => [
                'type' => 'DATETIME', 'null' => true, 'after' => 'auto_update_last_local_date',
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('server_components', [
            'auto_update_last_local_date', 'auto_update_next_at',
        ]);
    }
}
