<?php

namespace Tests\Unit;

use App\Services\MetadataService;
use CodeIgniter\Test\CIUnitTestCase;

final class MetadataServiceTest extends CIUnitTestCase
{
    public function testExtractsXmpUltraHdrGainMapAndIccDisplayP3FromJpegHeaders(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'chege_meta_test_');
        self::assertNotFalse($tmp);

        try {
            $xmpXml = '<x:xmpmeta xmlns:x="adobe:ns:meta/">'
                . '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
                . '<rdf:Description xmlns:hdrgm="http://ns.adobe.com/hdr-gain-map/1.0/" hdrgm:Version="1.0">'
                . '<Container:Item Item:Semantic="GainMap" Item:Mime="image/jpeg" Item:Length="608342"/>'
                . '</rdf:Description></rdf:RDF></x:xmpmeta>';
            $app1Payload = "http://ns.adobe.com/xap/1.0/\x00" . $xmpXml;
            $app1Seg     = "\xFF\xE1" . pack('n', strlen($app1Payload) + 2) . $app1Payload;

            $iccBody     = str_repeat("\x00", 128) . "Display P3\x00";
            $app2Payload = "ICC_PROFILE\x00\x01\x01" . $iccBody;
            $app2Seg     = "\xFF\xE2" . pack('n', strlen($app2Payload) + 2) . $app2Payload;

            // Minimal valid JPEG SOI + APP1 + APP2 + SOS + EOI
            $jpeg = "\xFF\xD8" . $app1Seg . $app2Seg . "\xFF\xDA\x00\x02\xFF\xD9";
            file_put_contents($tmp, $jpeg);

            $service = new MetadataService();
            $meta    = $service->extractFromFile($tmp);

            self::assertIsArray($meta);
            self::assertNotNull($meta['exif']);

            $decoded = json_decode((string) $meta['exif'], true);
            self::assertIsArray($decoded);
            self::assertTrue($decoded['UltraHDR'] ?? false);
            self::assertSame(608342, $decoded['GainMapLength'] ?? null);
            self::assertSame('Display P3', $decoded['ColorProfile'] ?? null);
        } finally {
            @unlink($tmp);
        }
    }

    public function testReturnsNullForMissingFile(): void
    {
        $service = new MetadataService();
        self::assertNull($service->extractFromFile('/nonexistent/chege_missing_file.jpg'));
    }
}
