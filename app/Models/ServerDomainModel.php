<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class ServerDomainModel extends Model
{
    protected $table = 'server_domains';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = ['server_id', 'user_id', 'domain', 'role'];
}
