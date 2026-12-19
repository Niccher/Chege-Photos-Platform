<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class WidenAuthTokenColumnForSha256 extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('tbl_auth_tokens')) {
            return;
        }

        // Widen `token` from VARCHAR(8) to VARCHAR(64) so SHA-256 hashes (64 hex chars)
        // persist cleanly under MySQL 8.4 STRICT_TRANS_TABLES.
        $this->forge->modifyColumn('tbl_auth_tokens', [
            'token' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
            ],
        ]);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('tbl_auth_tokens')) {
            return;
        }

        // Only shrink back if no 64-char hashed rows exceed 8 chars
        $maxLenRow = $this->db->table('tbl_auth_tokens')
            ->selectMax('CHAR_LENGTH(token)', 'max_len')
            ->get()
            ->getRowArray();

        if ((int) ($maxLenRow['max_len'] ?? 0) <= 8) {
            $this->forge->modifyColumn('tbl_auth_tokens', [
                'token' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 8,
                    'null'       => false,
                ],
            ]);
        }
    }
}
