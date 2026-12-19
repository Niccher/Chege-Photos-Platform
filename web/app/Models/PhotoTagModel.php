<?php

namespace App\Models;

use CodeIgniter\Model;

class PhotoTagModel extends Model
{
    public const CATEGORY_GEOGRAPHY = 'geography';
    public const CATEGORY_PETS      = 'pets';
    public const CATEGORY_MOMENTS   = 'moments';
    public const CATEGORY_PLACES    = 'places';
    public const CATEGORY_OBJECTS   = 'objects';
    public const CATEGORY_MANUAL    = 'manual';

    /**
     * Canonical UI metadata for tag categories across Explore, Analytics, and Gallery filters.
     *
     * @return array<string, array{label: string, short_label: string, icon: string, color: string}>
     */
    public static function getCategoryMeta(): array
    {
        return [
            self::CATEGORY_GEOGRAPHY => [
                'label'       => 'Geography & Nature',
                'short_label' => 'Geography',
                'icon'        => 'bi-tree',
                'color'       => '#2a9d8f',
            ],
            self::CATEGORY_PETS => [
                'label'       => 'Pets & Wildlife',
                'short_label' => 'Pets',
                'icon'        => 'bi-hearts',
                'color'       => '#e9c46a',
            ],
            self::CATEGORY_MOMENTS => [
                'label'       => 'Moments & Activities',
                'short_label' => 'Moments',
                'icon'        => 'bi-stars',
                'color'       => '#f4a261',
            ],
            self::CATEGORY_PLACES => [
                'label'       => 'Places & Documents',
                'short_label' => 'Places',
                'icon'        => 'bi-building',
                'color'       => '#457b9d',
            ],
            self::CATEGORY_OBJECTS => [
                'label'       => 'Objects & Things',
                'short_label' => 'Objects',
                'icon'        => 'bi-box-seam',
                'color'       => '#6c8cff',
            ],
            self::CATEGORY_MANUAL => [
                'label'       => 'Custom Tags',
                'short_label' => 'Custom',
                'icon'        => 'bi-tag',
                'color'       => '#b084f5',
            ],
        ];
    }

    protected $table            = 'tbl_photo_tags';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $allowedFields    = ['photo_id', 'tag', 'category', 'source', 'confidence', 'created_at'];

    protected $useTimestamps = true;
    protected $createdField  = 'created_at';
    protected $updatedField  = '';
}
