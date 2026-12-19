<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddCategoryAndSourceToPhotoTags extends Migration
{
    private const PET_TAGS = [
        'bird', 'cat', 'dog', 'horse', 'sheep',
        'cow', 'elephant', 'bear', 'zebra', 'giraffe',
    ];

    public function up()
    {
        if (! $this->db->tableExists('tbl_photo_tags')) {
            return;
        }

        $fields = [];

        if (! $this->db->fieldExists('category', 'tbl_photo_tags')) {
            $fields['category'] = [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'objects',
                'null'       => false,
                'after'      => 'tag',
            ];
        }

        if (! $this->db->fieldExists('source', 'tbl_photo_tags')) {
            $fields['source'] = [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'yolov8n',
                'null'       => false,
                'after'      => 'category',
            ];
        }

        if (! empty($fields)) {
            $this->forge->addColumn('tbl_photo_tags', $fields);
        }

        // Backfill existing YOLO animal tags into the unified 'pets' category
        try {
            $this->db->table('tbl_photo_tags')
                ->whereIn('tag', self::PET_TAGS)
                ->where('category', 'objects')
                ->update(['category' => 'pets']);
        } catch (\Throwable $e) {
            log_message('warning', 'Photo tags pet category backfill skipped: ' . $e->getMessage());
        }

        // Add composite indexes for scoped ML rescans and grouped Explore/Analytics queries
        $indexes = [
            'idx_photo_tags_photo_source' => 'ALTER TABLE `tbl_photo_tags` ADD INDEX `idx_photo_tags_photo_source` (`photo_id`, `source`)',
            'idx_photo_tags_category_tag' => 'ALTER TABLE `tbl_photo_tags` ADD INDEX `idx_photo_tags_category_tag` (`category`, `tag`)',
        ];
        foreach ($indexes as $sql) {
            try {
                $this->db->query($sql);
            } catch (\Throwable $e) {
                // Index may already exist
            }
        }

        // Refresh compatibility view so `photo_tags` includes the new columns
        try {
            $this->db->query('CREATE OR REPLACE VIEW `photo_tags` AS SELECT * FROM `tbl_photo_tags`');
        } catch (\Throwable $e) {
            // View may not exist yet on fresh install
        }
    }

    public function down()
    {
        if (! $this->db->tableExists('tbl_photo_tags')) {
            return;
        }

        foreach (['idx_photo_tags_photo_source', 'idx_photo_tags_category_tag'] as $idx) {
            try {
                $this->db->query("ALTER TABLE `tbl_photo_tags` DROP INDEX `{$idx}`");
            } catch (\Throwable $e) {
            }
        }

        foreach (['source', 'category'] as $col) {
            if ($this->db->fieldExists($col, 'tbl_photo_tags')) {
                $this->forge->dropColumn('tbl_photo_tags', $col);
            }
        }

        try {
            $this->db->query('CREATE OR REPLACE VIEW `photo_tags` AS SELECT * FROM `tbl_photo_tags`');
        } catch (\Throwable $e) {
        }
    }
}
