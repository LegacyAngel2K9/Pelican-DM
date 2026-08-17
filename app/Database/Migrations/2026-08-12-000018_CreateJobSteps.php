<?php
declare(strict_types=1);
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class CreateJobSteps extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true,'auto_increment'=>true],
            'job_id'=>['type'=>'BIGINT','constraint'=>20,'unsigned'=>true], 'step_key'=>['type'=>'VARCHAR','constraint'=>64],
            'name'=>['type'=>'VARCHAR','constraint'=>160], 'sequence'=>['type'=>'SMALLINT','constraint'=>5,'unsigned'=>true],
            'progress_weight'=>['type'=>'SMALLINT','constraint'=>5,'unsigned'=>true],
            'status'=>['type'=>'VARCHAR','constraint'=>24,'default'=>'pending'], 'message'=>['type'=>'TEXT','null'=>true],
            'started_at'=>['type'=>'DATETIME','null'=>true], 'finished_at'=>['type'=>'DATETIME','null'=>true],
            'created_at'=>['type'=>'DATETIME'], 'updated_at'=>['type'=>'DATETIME'],
        ]);
        $this->forge->addKey('id',true); $this->forge->addUniqueKey(['job_id','step_key']);
        $this->forge->addKey(['job_id','sequence']); $this->forge->addForeignKey('job_id','provisioning_jobs','id','CASCADE','CASCADE');
        $this->forge->createTable('job_steps',true,['ENGINE'=>'InnoDB']);
    }
    public function down(): void { $this->forge->dropTable('job_steps',true); }
}
