<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

final class RolesSeeder extends Seeder
{
    public function run(): void
    {
        $now = date('Y-m-d H:i:s');

        foreach ([
            ['name' => 'administrator', 'display_name' => 'Administrator'],
            ['name' => 'customer', 'display_name' => 'Customer'],
        ] as $role) {
            $exists = $this->db->table('roles')->where('name', $role['name'])->countAllResults() > 0;

            if (! $exists) {
                $this->db->table('roles')->insert($role + [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
