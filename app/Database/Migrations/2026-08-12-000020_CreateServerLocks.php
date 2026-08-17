<?php
declare(strict_types=1);
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class CreateServerLocks extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'server_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true], 'job_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true],
            'owner'=>['type'=>'VARCHAR','constraint'=>120], 'lock_token'=>['type'=>'CHAR','constraint'=>64],
            'lease_expires_at'=>['type'=>'DATETIME'], 'heartbeat_at'=>['type'=>'DATETIME'],
            'created_at'=>['type'=>'DATETIME'], 'updated_at'=>['type'=>'DATETIME'],
        ]);
        $this->forge->addKey('server_id',true); $this->forge->addUniqueKey('lock_token'); $this->forge->addKey('job_id');
        $this->forge->addForeignKey('server_id','servers','id','CASCADE','CASCADE');
        $this->forge->addForeignKey('job_id','provisioning_jobs','id','CASCADE','CASCADE');
        $this->forge->createTable('server_locks',true,['ENGINE'=>'InnoDB']);
    }
    public function down(): void { $this->forge->dropTable('server_locks',true); }
}
