<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanLatestVersionModel extends Model
{
    protected $table = 'pelican_latest_versions';
    protected $primaryKey = 'component';
    protected $useAutoIncrement = false;
    protected $returnType = 'array';
    protected $useTimestamps = false;
    protected $protectFields = true;
    protected $allowedFields = ['component', 'release_id', 'version', 'tag', 'checked_at', 'updated_at'];
}
