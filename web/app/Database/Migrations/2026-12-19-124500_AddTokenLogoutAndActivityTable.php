<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddTokenLogoutAndActivityTable extends Migration
{
    public function up(): void
    {
        // 1. Add logout tracking columns to tbl_auth_tokens
        if ($this->db->tableExists('tbl_auth_tokens')) {
            $fields = [];
            if (! $this->db->fieldExists('logged_out_at', 'tbl_auth_tokens')) {
                $fields['logged_out_at'] = [
                    'type'  => 'DATETIME',
                    'null'  => true,
                    'after' => 'last_tested_at',
                ];
            }
            if (! $this->db->fieldExists('logout_source', 'tbl_auth_tokens')) {
                $fields['logout_source'] = [
                    'type'       => 'VARCHAR',
                    'constraint' => 20,
                    'null'       => true,
                    'after'      => 'logged_out_at',
                ];
            }
            if (! empty($fields)) {
                $this->forge->addColumn('tbl_auth_tokens', $fields);
            }
        }

        // 2. Create per-token activity log table
        if (! $this->db->tableExists('tbl_token_activity')) {
            $this->forge->addField([
                'id' => [
                    'type'           => 'INT',
                    'constraint'     => 11,
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'user_id' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                ],
                'auth_token_id' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
                'access_token_id' => [
                    'type'       => 'INT',
                    'constraint' => 11,
                    'unsigned'   => true,
                    'null'       => true,
                ],
                'action' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 40,
                ],
                'summary' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 255,
                ],
                'ip_address' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 45,
                    'null'       => true,
                ],
                'created_at' => [
                    'type' => 'DATETIME',
                ],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['user_id', 'auth_token_id', 'created_at']);
            $this->forge->addKey(['user_id', 'access_token_id', 'created_at']);
            $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE');
            $this->forge->createTable('tbl_token_activity', true);
        }
    }

    public function down(): void
    {
        if ($this->db->tableExists('tbl_token_activity')) {
            $this->forge->dropTable('tbl_token_activity', true);
        }

        if ($this->db->tableExists('tbl_auth_tokens')) {
            foreach (['logout_source', 'logged_out_at'] as $col) {
                if ($this->db->fieldExists($col, 'tbl_auth_tokens')) {
                    $this->forge->dropColumn('tbl_auth_tokens', $col);
                }
            }
        }
    }
}
