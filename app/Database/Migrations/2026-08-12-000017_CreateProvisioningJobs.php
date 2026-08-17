<?php
declare(strict_types=1);
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class CreateProvisioningJobs extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true,'auto_increment'=>true],
            'user_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true],
            'server_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true],
            'type'=>['type'=>'VARCHAR','constraint'=>40], 'status'=>['type'=>'VARCHAR','constraint'=>24,'default'=>'queued'],
            'priority'=>['type'=>'SMALLINT','constraint'=>6,'default'=>0], 'payload_json'=>['type'=>'MEDIUMTEXT','null'=>true],
            'progress_percent'=>['type'=>'DECIMAL','constraint'=>'5,2','default'=>'0.00'],
            'attempts'=>['type'=>'SMALLINT','constraint'=>5,'unsigned'=>true,'default'=>0],
            'max_attempts'=>['type'=>'SMALLINT','constraint'=>5,'unsigned'=>true,'default'=>3],
            'available_at'=>['type'=>'DATETIME'], 'claimed_by'=>['type'=>'VARCHAR','constraint'=>120,'null'=>true],
            'claim_token'=>['type'=>'CHAR','constraint'=>64,'null'=>true], 'claimed_at'=>['type'=>'DATETIME','null'=>true],
            'claim_expires_at'=>['type'=>'DATETIME','null'=>true], 'heartbeat_at'=>['type'=>'DATETIME','null'=>true],
            'cancel_requested_at'=>['type'=>'DATETIME','null'=>true], 'started_at'=>['type'=>'DATETIME','null'=>true],
            'finished_at'=>['type'=>'DATETIME','null'=>true], 'last_error'=>['type'=>'TEXT','null'=>true],
            'created_at'=>['type'=>'DATETIME'], 'updated_at'=>['type'=>'DATETIME'],
        ]);
        $this->forge->addKey('id',true); $this->forge->addUniqueKey('claim_token');
        $this->forge->addKey(['status','available_at','priority']); $this->forge->addKey(['user_id','created_at']);
        $this->forge->addKey(['server_id','status','type']);
        $this->forge->addForeignKey('user_id','users','id','CASCADE','CASCADE');
        $this->forge->addForeignKey('server_id','servers','id','CASCADE','CASCADE');
        $this->forge->createTable('provisioning_jobs',true,['ENGINE'=>'InnoDB']);
    }
    public function down(): void { $this->forge->dropTable('provisioning_jobs',true); }
}
