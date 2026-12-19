<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddAuditColumnsToAuthTokens extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('tbl_auth_tokens')) {
            return;
        }

        $fields = [];

        if (! $this->db->fieldExists('device_brand', 'tbl_auth_tokens')) {
            $fields['device_brand'] = [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'after'      => 'device_name',
            ];
        }
        if (! $this->db->fieldExists('last_tested_at', 'tbl_auth_tokens')) {
            $fields['last_tested_at'] = [
                'type'  => 'DATETIME',
                'null'  => true,
                'after' => 'used_at',
            ];
        }
        if (! $this->db->fieldExists('last_status', 'tbl_auth_tokens')) {
            $fields['last_status'] = [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'pending',
                'null'       => false,
                'after'      => 'last_tested_at',
            ];
        }
        if (! $this->db->fieldExists('last_error', 'tbl_auth_tokens')) {
            $fields['last_error'] = [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'after'      => 'last_status',
            ];
        }
        if (! $this->db->fieldExists('attempt_count', 'tbl_auth_tokens')) {
            $fields['attempt_count'] = [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
                'after'      => 'last_error',
            ];
        }
        if (! $this->db->fieldExists('access_token_id', 'tbl_auth_tokens')) {
            $fields['access_token_id'] = [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'after'      => 'user_id',
            ];
        }

        if (! empty($fields)) {
            $this->forge->addColumn('tbl_auth_tokens', $fields);
        }

        // Backfill already-used legacy rows so they display accurately
        try {
            $this->db->table('tbl_auth_tokens')
                ->where('is_used', 1)
                ->where('last_status', 'pending')
                ->update([
                    'last_status'   => 'success',
                    'attempt_count' => 1,
                ]);
            $this->db->query('UPDATE `tbl_auth_tokens` SET `last_tested_at` = `used_at` WHERE `is_used` = 1 AND `last_tested_at` IS NULL AND `used_at` IS NOT NULL');
        } catch (\Throwable $e) {
            log_message('warning', 'Auth token audit backfill skipped: ' . $e->getMessage());
        }

        try {
            $this->db->query('ALTER TABLE `tbl_auth_tokens` ADD INDEX `idx_auth_tokens_access_token_id` (`access_token_id`)');
        } catch (\Throwable $e) {
            // Index may already exist
        }
    }

    public function down(): void
    {
        if (! $this->db->tableExists('tbl_auth_tokens')) {
            return;
        }

        try {
            $this->db->query('ALTER TABLE `tbl_auth_tokens` DROP INDEX `idx_auth_tokens_access_token_id`');
        } catch (\Throwable $e) {
        }

        foreach (['access_token_id', 'attempt_count', 'last_error', 'last_status', 'last_tested_at', 'device_brand'] as $col) {
            if ($this->db->fieldExists($col, 'tbl_auth_tokens')) {
                $this->forge->dropColumn('tbl_auth_tokens', $col);
            }
        }
    }
}
