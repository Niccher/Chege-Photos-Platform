<?php

namespace App\Models;

use CodeIgniter\Model;

class AuthTokenModel extends Model
{
    protected $table            = 'tbl_auth_tokens';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = ['user_id', 'access_token_id', 'token', 'description', 'scopes', 'is_used',
                                   'used_at', 'last_tested_at', 'logged_out_at', 'logout_source', 'last_status', 'last_error', 'attempt_count',
                                   'expires_at', 'device_id', 'device_uuid', 'device_name', 'device_brand', 'device_fingerprint',
                                   'os_version', 'screen_metrics', 'locale', 'timezone', 'kernel_version'];

    protected bool $allowEmptyInserts = false;
    protected bool $updateOnlyChanged = true;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';
}
