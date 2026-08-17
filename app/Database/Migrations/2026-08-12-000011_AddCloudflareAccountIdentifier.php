<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class AddCloudflareAccountIdentifier extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('cloudflare_accounts', [
            'account_identifier' => [
                'type'       => 'CHAR',
                'constraint' => 32,
                'null'       => true,
                'after'      => 'name',
            ],
        ]);
        $this->forge->addKey(['user_id', 'account_identifier']);
        $this->forge->processIndexes('cloudflare_accounts');
    }

    public function down(): void
    {
        $this->forge->dropColumn('cloudflare_accounts', 'account_identifier');
    }
}
