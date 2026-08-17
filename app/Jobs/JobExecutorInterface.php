<?php
declare(strict_types=1);
namespace App\Jobs;
interface JobExecutorInterface { /** @param array<string,mixed> $job */ public function execute(array $job,JobExecutionContext $context):void; }
