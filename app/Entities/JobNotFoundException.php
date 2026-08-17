<?php
declare(strict_types=1);
namespace App\Entities;
final class JobNotFoundException extends JobException
{
    public function __construct(){ parent::__construct('The job does not exist or does not belong to your account.'); }
}
