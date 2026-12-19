<?php

namespace Tests\Unit;

use App\Models\PhotoTagModel;
use CodeIgniter\Test\CIUnitTestCase;

final class PhotoTagCategoryTest extends CIUnitTestCase
{
    public function testCategoryMetaCoversAllCanonicalGroups(): void
    {
        $meta = PhotoTagModel::getCategoryMeta();

        $expectedKeys = [
            PhotoTagModel::CATEGORY_GEOGRAPHY,
            PhotoTagModel::CATEGORY_PETS,
            PhotoTagModel::CATEGORY_MOMENTS,
            PhotoTagModel::CATEGORY_PLACES,
            PhotoTagModel::CATEGORY_OBJECTS,
            PhotoTagModel::CATEGORY_MANUAL,
        ];

        $this->assertSame($expectedKeys, array_keys($meta));

        foreach ($meta as $key => $info) {
            $this->assertNotEmpty($info['label'], "Category {$key} must define a label");
            $this->assertNotEmpty($info['short_label'], "Category {$key} must define a short_label");
            $this->assertStringStartsWith('bi-', $info['icon'], "Category {$key} icon must be a Bootstrap Icon class");
            $this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{6}$/', $info['color'], "Category {$key} color must be hex");
        }
    }

    public function testPhotoTagModelAllowsCategoryAndSourceFields(): void
    {
        $ref = new \ReflectionProperty(PhotoTagModel::class, 'allowedFields');
        $ref->setAccessible(true);
        $allowed = $ref->getValue(new PhotoTagModel());

        $this->assertContains('photo_id', $allowed);
        $this->assertContains('tag', $allowed);
        $this->assertContains('category', $allowed);
        $this->assertContains('source', $allowed);
        $this->assertContains('confidence', $allowed);
    }
}
