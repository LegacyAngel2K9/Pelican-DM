<?php

declare(strict_types=1);

namespace App\Models;

use CodeIgniter\Model;

final class PelicanReleaseModel extends Model
{
    protected $table = 'pelican_releases';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;
    protected $useTimestamps = true;
    protected $protectFields = true;
    protected $allowedFields = [
        'component', 'github_release_id', 'tag', 'version', 'name', 'html_url',
        'is_prerelease', 'is_draft', 'published_at', 'discovered_at', 'raw_metadata',
    ];
}
