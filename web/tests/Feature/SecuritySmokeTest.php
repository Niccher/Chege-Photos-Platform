<?php

namespace Tests\Feature;

use App\Services\MetadataService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

final class SecuritySmokeTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    public function testHealthEndpointReturnsOkWithoutPhpVersion(): void
    {
        $result = $this->get('api/v1/health');
        $result->assertStatus(200);

        $json = json_decode($result->getJSON(), true);
        $this->assertIsArray($json);
        $this->assertSame('ok', $json['status'] ?? null);
        $this->assertArrayNotHasKey('php_version', $json);
    }

    public function testDebugRoutesAreRemoved(): void
    {
        $this->get('test-ping')->assertStatus(404);
        $this->get('api/v1/test')->assertStatus(404);
        $this->get('api/v1/test2')->assertStatus(404);
    }

    public function testProtectedApiRejectsUnauthenticatedRequests(): void
    {
        $result = $this->get('api/v1/photos');
        $this->assertContains($result->response()->getStatusCode(), [401, 403]);
    }

    public function testMetadataServiceHandlesMissingFileSafely(): void
    {
        $service = new MetadataService();
        $res     = $service->extractFromFile('/nonexistent/chege_test_file.jpg');
        if ($res !== null) {
            $this->assertNull($res['exif']);
            $this->assertNull($res['taken_at']);
        } else {
            $this->assertNull($res);
        }
    }
}
