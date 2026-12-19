<?php

namespace Tests\Unit;

use App\Controllers\ChunkedUpload;
use App\Services\Storage\StorageManager;
use CodeIgniter\Test\CIUnitTestCase;

final class ChunkedUploadConfigTest extends CIUnitTestCase
{
    public function testChunkSizeRespectsS3Bounds(): void
    {
        $chunkSize = ChunkedUpload::getConfiguredChunkSizeBytes();
        $this->assertGreaterThanOrEqual(5242880, $chunkSize);
        $this->assertLessThanOrEqual(33554432, $chunkSize);
    }

    public function testChunkThresholdRespectsMinimumBound(): void
    {
        $threshold = ChunkedUpload::getConfiguredThresholdBytes();
        $this->assertGreaterThanOrEqual(5242880, $threshold);
    }

    public function testMaxConcurrentPerUserIsBounded(): void
    {
        $maxConcurrent = ChunkedUpload::getMaxConcurrentPerUser();
        $this->assertGreaterThanOrEqual(1, $maxConcurrent);
        $this->assertLessThanOrEqual(6, $maxConcurrent);
    }

    public function testCompleteMultipartUploadRejectsEmptyParts(): void
    {
        $storage = new StorageManager([
            'driver'    => 'minio',
            'endpoint'  => 'http://minio:9000',
            'bucket'    => 'chege-photos',
            'accessKey' => 'test',
            'secretKey' => 'test',
        ]);

        $res = $storage->completeMultipartUpload('uploads/users/1/test.mp4', 'fake-upload-id', []);
        $this->assertFalse($res['success']);
        $this->assertStringContainsString('No uploaded parts', $res['error']);
    }
}
