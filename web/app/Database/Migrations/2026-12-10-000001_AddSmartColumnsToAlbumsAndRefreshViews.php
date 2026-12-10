<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddSmartColumnsToAlbumsAndRefreshViews extends Migration
{
    public function up()
    {
        // 1. Add missing smart album columns to tbl_albums
        $albumFields = [];
        if (! $this->db->fieldExists('is_smart', 'tbl_albums')) {
            $albumFields['is_smart'] = [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ];
        }
        if (! $this->db->fieldExists('smart_rules', 'tbl_albums')) {
            $albumFields['smart_rules'] = [
                'type' => 'JSON',
                'null' => true,
            ];
        }
        if (! empty($albumFields)) {
            $this->forge->addColumn('tbl_albums', $albumFields);
        }

        // 2. Add missing expires_at column to tbl_auth_tokens (used by auth:prune-tokens)
        if ($this->db->tableExists('tbl_auth_tokens') && ! $this->db->fieldExists('expires_at', 'tbl_auth_tokens')) {
            $this->forge->addColumn('tbl_auth_tokens', [
                'expires_at' => [
                    'type' => 'DATETIME',
                    'null' => true,
                ],
            ]);
        }

        // 3. Refresh compatibility views so MySQL picks up newly added columns
        $this->refreshCompatibilityViews();
    }

    public function down()
    {
        foreach (['is_smart', 'smart_rules'] as $col) {
            if ($this->db->fieldExists($col, 'tbl_albums')) {
                $this->forge->dropColumn('tbl_albums', $col);
            }
        }
        if ($this->db->tableExists('tbl_auth_tokens') && $this->db->fieldExists('expires_at', 'tbl_auth_tokens')) {
            $this->forge->dropColumn('tbl_auth_tokens', 'expires_at');
        }

        $this->refreshCompatibilityViews();
    }

    private function refreshCompatibilityViews(): void
    {
        foreach (['albums' => 'tbl_albums', 'photos' => 'tbl_photos'] as $view => $table) {
            if ($this->db->tableExists($table)) {
                try {
                    $this->db->query("CREATE OR REPLACE VIEW `{$view}` AS SELECT * FROM `{$table}`");
                } catch (\Throwable $e) {
                    log_message('warning', "Could not refresh compatibility view {$view}: " . $e->getMessage());
                }
            }
        }
    }
}
