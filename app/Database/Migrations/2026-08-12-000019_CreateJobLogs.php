<?php
declare(strict_types=1);
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class CreateJobLogs extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true,'auto_increment'=>true],
            'job_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true], 'sequence'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true],
            'level'=>['type'=>'VARCHAR','constraint'=>16,'default'=>'info'], 'step_key'=>['type'=>'VARCHAR','constraint'=>64,'null'=>true],
            'message'=>['type'=>'TEXT'], 'created_at'=>['type'=>'DATETIME'],
        ]);
        $this->forge->addKey('id',true); $this->forge->addUniqueKey(['job_id','sequence']);
        $this->forge->addKey(['job_id','created_at']); $this->forge->addForeignKey('job_id','provisioning_jobs','id','CASCADE','CASCADE');
        $this->forge->createTable('job_logs',true,['ENGINE'=>'InnoDB']);
    }
    public function down(): void { $this->forge->dropTable('job_logs',true); }
}
