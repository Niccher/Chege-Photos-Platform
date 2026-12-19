<?php

namespace App\Services;

class MetadataService
{
    /**
     * Extract rich EXIF, GPS, timezone/sub-second, ICC color profile, Ultra HDR GainMap,
     * and camera hint metadata from an image file.
     *
     * @return array{taken_at: ?string, lat: ?float, lng: ?float, exif: ?string}|null
     */
    public function extractFromFile(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $result = [
            'taken_at' => null,
            'lat'      => null,
            'lng'      => null,
            'exif'     => null,
        ];

        $richExif = [];

        try {
            // Dimensions & megapixels
            $imgSize = @getimagesize($path);
            if (is_array($imgSize) && ! empty($imgSize[0]) && ! empty($imgSize[1])) {
                $mp = round(((int) $imgSize[0] * (int) $imgSize[1]) / 1_000_000, 1);
                if ($mp > 0) {
                    $richExif['Megapixels'] = $mp;
                }
            }

            if (function_exists('exif_read_data')) {
                $exif = @exif_read_data($path, 'ANY_TAG', true, false);
                if (is_array($exif)) {
                    // 1. Extract Date (try multiple fields)
                    if (! empty($exif['EXIF']['DateTimeOriginal'])) {
                        $ts = strtotime((string) $exif['EXIF']['DateTimeOriginal']);
                        if ($ts !== false) {
                            $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                        }
                    } elseif (! empty($exif['EXIF']['DateTimeDigitized'])) {
                        $ts = strtotime((string) $exif['EXIF']['DateTimeDigitized']);
                        if ($ts !== false) {
                            $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                        }
                    } elseif (! empty($exif['IFD0']['DateTime'])) {
                        $ts = strtotime((string) $exif['IFD0']['DateTime']);
                        if ($ts !== false) {
                            $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                        }
                    } elseif (! empty($exif['FILE']['FileDateTime'])) {
                        $result['taken_at'] = date('Y-m-d H:i:s', (int) $exif['FILE']['FileDateTime']);
                    }

                    // 2. Extract GPS Lat / Lng
                    if (isset($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef'], $exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef'])) {
                        $result['lat'] = $this->getGpsValue($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef']);
                        $result['lng'] = $this->getGpsValue($exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef']);
                    }

                    // 3. IFD0 fields
                    foreach (['Make', 'Model', 'Software', 'Artist', 'Copyright', 'Orientation', 'ImageDescription'] as $k) {
                        if (isset($exif['IFD0'][$k]) && $exif['IFD0'][$k] !== '') {
                            $clean = $this->sanitizeExifValue($exif['IFD0'][$k]);
                            if ($clean !== null && $clean !== '') {
                                $richExif[$k] = $clean;
                            }
                        }
                    }

                    // 4. EXIF camera, lens, exposure & precise timing fields
                    $exifFields = [
                        'ExposureTime', 'FNumber', 'ISOSpeedRatings', 'FocalLength',
                        'FocalLengthIn35mmFilm', 'ExposureBiasValue', 'MaxApertureValue',
                        'BrightnessValue', 'MeteringMode', 'ExposureProgram', 'Flash', 'WhiteBalance',
                        'DigitalZoomRatio', 'SceneCaptureType', 'Contrast', 'Saturation',
                        'Sharpness', 'SubjectDistance', 'LightSource', 'ColorSpace',
                        'ExposureMode', 'SensingMethod', 'FileSource', 'SceneType',
                        'CustomRendered', 'GainControl',
                        'LensMake', 'LensModel',
                        'DateTimeOriginal', 'DateTimeDigitized',
                        'SubSecTime', 'SubSecTimeOriginal', 'SubSecTimeDigitized',
                        'OffsetTime', 'OffsetTimeOriginal', 'OffsetTimeDigitized',
                    ];
                    foreach ($exifFields as $k) {
                        if (isset($exif['EXIF'][$k]) && $exif['EXIF'][$k] !== '') {
                            $clean = $this->sanitizeExifValue($exif['EXIF'][$k]);
                            if ($clean !== null && $clean !== '') {
                                $richExif[$k] = $clean;
                            }
                        }
                    }

                    // PHP ext-exif exposes EXIF 2.31 timezone offset tags by hex ID
                    $offsetTagMap = [
                        'UndefinedTag:0x9010' => 'OffsetTime',
                        'UndefinedTag:0x9011' => 'OffsetTimeOriginal',
                        'UndefinedTag:0x9012' => 'OffsetTimeDigitized',
                    ];
                    foreach ($offsetTagMap as $rawKey => $canonicalKey) {
                        if (! isset($richExif[$canonicalKey]) && ! empty($exif['EXIF'][$rawKey])) {
                            $clean = $this->sanitizeExifValue($exif['EXIF'][$rawKey]);
                            if ($clean !== null && $clean !== '') {
                                $richExif[$canonicalKey] = $clean;
                            }
                        }
                    }

                    // Sanitize OEM UserComment (e.g. MediaTek bokeh/scene/illum/humanIn hints)
                    if (! empty($exif['EXIF']['UserComment'])) {
                        $comment = $this->cleanExifAscii((string) $exif['EXIF']['UserComment']);
                        if ($comment !== '') {
                            $richExif['UserComment'] = $comment;
                            $hints = $this->parseCameraHints($comment);
                            if (! empty($hints)) {
                                $richExif['CameraHints'] = $hints;
                            }
                        }
                    }

                    // 5. Full GPS tags
                    $gpsFields = [
                        'GPSLatitudeRef', 'GPSLatitude', 'GPSLongitudeRef', 'GPSLongitude',
                        'GPSAltitudeRef', 'GPSAltitude', 'GPSDateStamp', 'GPSTimeStamp',
                        'GPSProcessingMethod', 'GPSImgDirectionRef', 'GPSImgDirection',
                        'GPSMapDatum', 'GPSSpeedRef', 'GPSSpeed', 'GPSTrackRef', 'GPSTrack',
                    ];
                    foreach ($gpsFields as $k) {
                        if (! isset($exif['GPS'][$k])) {
                            continue;
                        }
                        if ($k === 'GPSAltitudeRef') {
                            $rawRef = $exif['GPS'][$k];
                            $richExif[$k] = $this->normalizeAltitudeRef($rawRef);
                        } elseif ($k === 'GPSProcessingMethod') {
                            $method = $this->cleanExifAscii((string) $exif['GPS'][$k]);
                            if ($method !== '') {
                                $richExif[$k] = $method;
                            }
                        } else {
                            $clean = $this->sanitizeExifValue($exif['GPS'][$k]);
                            if ($clean !== null && $clean !== '') {
                                $richExif[$k] = $clean;
                            }
                        }
                    }

                    // Derived signed altitude in meters
                    if (isset($richExif['GPSAltitude'])) {
                        $altMag = $this->gpsToFloat($richExif['GPSAltitude']);
                        $isBelow = isset($richExif['GPSAltitudeRef']) && (string) $richExif['GPSAltitudeRef'] === '1';
                        $richExif['AltitudeMeters'] = round($isBelow ? -abs($altMag) : $altMag, 2);
                    }

                    // Derived UTC GPS timestamp string
                    $gpsUtc = $this->formatGpsUtc($exif['GPS']['GPSDateStamp'] ?? null, $exif['GPS']['GPSTimeStamp'] ?? null);
                    if ($gpsUtc !== null) {
                        $richExif['GPSTimeUTC'] = $gpsUtc;
                    }

                    if (isset($exif['THUMBNAIL']['THUMBNAIL_FORMAT'])) {
                        $richExif['ThumbnailFormat'] = $exif['THUMBNAIL']['THUMBNAIL_FORMAT'];
                    }
                    if (isset($exif['COMPUTED']['ApertureFNumber'])) {
                        $richExif['ApertureFNumber'] = $exif['COMPUTED']['ApertureFNumber'];
                    }
                    if (isset($exif['COMPUTED']['CCDWidth'])) {
                        $richExif['CCDWidth'] = $exif['COMPUTED']['CCDWidth'];
                    }
                }
            }

            // 6. Pure-PHP JPEG APP1 (XMP Ultra HDR GainMap) & APP2 (ICC Display P3 / color profile) scan
            $jpegExtras = $this->extractJpegExtendedHeaders($path);
            foreach ($jpegExtras as $k => $v) {
                $richExif[$k] = $v;
            }

            if (! empty($richExif)) {
                $encoded = json_encode($richExif, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $result['exif'] = $encoded !== false ? $encoded : null;
            }
        } catch (\Throwable $e) {
            log_message('warning', 'EXIF extraction error: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Scans JPEG APP1 (XMP) and APP2 (ICC_PROFILE) header segments without external binaries.
     *
     * @return array<string, mixed>
     */
    private function extractJpegExtendedHeaders(string $path): array
    {
        $extras = [];
        $fp = @fopen($path, 'rb');
        if (! $fp) {
            return $extras;
        }

        try {
            $soi = fread($fp, 2);
            if ($soi !== "\xFF\xD8") {
                return $extras;
            }

            $iccChunks = [];
            $xmpXml    = '';
            $bytesRead = 2;
            $maxScan   = 1_048_576; // 1 MB header ceiling

            while (! feof($fp) && $bytesRead < $maxScan) {
                $byte = fread($fp, 1);
                if ($byte === '' || $byte === false) {
                    break;
                }
                $bytesRead++;
                if ($byte !== "\xFF") {
                    continue;
                }

                // Skip fill 0xFF bytes
                do {
                    $marker = fread($fp, 1);
                    if ($marker === '' || $marker === false) {
                        break 2;
                    }
                    $bytesRead++;
                } while ($marker === "\xFF");

                $code = ord($marker);
                // SOS (0xDA) or EOI (0xD9) -> end of header segments
                if ($code === 0xDA || $code === 0xD9) {
                    break;
                }
                // Standalone markers without length
                if ($code === 0x01 || ($code >= 0xD0 && $code <= 0xD7)) {
                    continue;
                }

                $lenBytes = fread($fp, 2);
                if (strlen($lenBytes) < 2) {
                    break;
                }
                $bytesRead += 2;
                $segLen = unpack('n', $lenBytes)[1] - 2;
                if ($segLen < 0) {
                    break;
                }

                if ($code === 0xE1 || $code === 0xE2) {
                    $payload = $segLen > 0 ? fread($fp, $segLen) : '';
                    $bytesRead += strlen($payload);

                    // APP1 XMP packet
                    if ($code === 0xE1 && str_starts_with($payload, "http://ns.adobe.com/xap/1.0/\x00")) {
                        $xmpXml .= substr($payload, 29);
                    }

                    // APP2 ICC_PROFILE
                    if ($code === 0xE2 && str_starts_with($payload, "ICC_PROFILE\x00") && strlen($payload) > 14) {
                        $seqNo = ord($payload[12]);
                        $iccChunks[$seqNo] = substr($payload, 14);
                    }
                } else {
                    if ($segLen > 0) {
                        fseek($fp, $segLen, SEEK_CUR);
                        $bytesRead += $segLen;
                    }
                }
            }

            if ($xmpXml !== '') {
                $hasGainMap = (bool) preg_match('/hdrgm:Version|Semantic=["\']GainMap["\']|<[^>]*Semantic>GainMap</i', $xmpXml);
                if ($hasGainMap) {
                    $extras['UltraHDR'] = true;
                    if (preg_match('/Semantic=["\']GainMap["\'][^>]*Length=["\'](\d+)["\']|Length=["\'](\d+)["\'][^>]*Semantic=["\']GainMap["\']/i', $xmpXml, $m)) {
                        $len = (int) ($m[1] !== '' ? $m[1] : $m[2]);
                        if ($len > 0) {
                            $extras['GainMapLength'] = $len;
                        }
                    }
                }
            }

            if (! empty($iccChunks)) {
                ksort($iccChunks);
                $iccData = implode('', $iccChunks);
                $profileName = $this->parseIccProfileName($iccData);
                if ($profileName !== null) {
                    $extras['ColorProfile'] = $profileName;
                }
            }
        } finally {
            fclose($fp);
        }

        return $extras;
    }

    private function parseIccProfileName(string $iccData): ?string
    {
        // Fast check for common named profiles inside ICC desc/mluc payload
        $known = ['Display P3', 'DCI-P3', 'Adobe RGB', 'ProPhoto RGB', 'Rec. 2020', 'BT.2020', 'sRGB'];
        // Decode UTF-16BE ASCII chars from mluc blocks too by stripping NUL bytes
        $collapsed = str_replace("\x00", '', $iccData);
        foreach ($known as $name) {
            if (stripos($collapsed, $name) !== false) {
                return $name;
            }
        }

        // Fallback: parse ICC 'desc' tag table (offset 128 = tag count)
        if (strlen($iccData) < 132) {
            return null;
        }
        $tagCount = unpack('N', substr($iccData, 128, 4))[1];
        $tagCount = min($tagCount, 64);
        for ($i = 0; $i < $tagCount; $i++) {
            $entryOffset = 132 + ($i * 12);
            if ($entryOffset + 12 > strlen($iccData)) {
                break;
            }
            $sig = substr($iccData, $entryOffset, 4);
            if ($sig === 'desc') {
                $offset = unpack('N', substr($iccData, $entryOffset + 4, 4))[1];
                $size   = unpack('N', substr($iccData, $entryOffset + 8, 4))[1];
                if ($offset + $size <= strlen($iccData) && $size >= 12) {
                    $tagData = substr($iccData, $offset, $size);
                    $type    = substr($tagData, 0, 4);
                    if ($type === 'desc' && $size >= 12) {
                        $strLen = unpack('N', substr($tagData, 8, 4))[1];
                        $raw    = substr($tagData, 12, max(0, min($strLen, $size - 12)));
                        $clean  = trim(preg_replace('/[^\x20-\x7E]/', '', $raw) ?? '');
                        if ($clean !== '') {
                            return $clean;
                        }
                    } elseif ($type === 'mluc' && $size >= 28) {
                        $strLen = unpack('N', substr($tagData, 20, 4))[1];
                        $strOff = unpack('N', substr($tagData, 24, 4))[1];
                        if ($strOff + $strLen <= $size && $strLen > 0) {
                            $utf16 = substr($tagData, $strOff, $strLen);
                            $clean = trim(preg_replace('/[^\x20-\x7E]/', '', str_replace("\x00", '', $utf16)) ?? '');
                            if ($clean !== '') {
                                return $clean;
                            }
                        }
                    }
                }
                break;
            }
        }

        return null;
    }

    private function normalizeAltitudeRef($rawRef): string
    {
        if (is_int($rawRef) || is_float($rawRef)) {
            return ((int) $rawRef === 1) ? '1' : '0';
        }
        $str = (string) $rawRef;
        if ($str === "\x01" || trim($str) === '1') {
            return '1';
        }
        return '0';
    }

    private function cleanExifAscii(string $raw): string
    {
        // Strip EXIF encoding header like "ASCII\0\0\0" or "UNICODE\0"
        $stripped = preg_replace('/^(ASCII|UNICODE|JIS)\x00+/i', '', $raw) ?? $raw;
        $stripped = str_replace("\x00", '', $stripped);
        $stripped = preg_replace('/[^\x20-\x7E]/', '', $stripped) ?? '';
        return trim($stripped);
    }

    /**
     * Parses MediaTek/OEM camera ISP key:value hints from UserComment if present.
     *
     * @return array<string, mixed>
     */
    private function parseCameraHints(string $comment): array
    {
        $hints = [];
        if (preg_match('/bokehtype:(\d+)/i', $comment, $m)) {
            $hints['bokeh'] = ((int) $m[1]) > 0;
        }
        if (preg_match('/illum:(\d+)/i', $comment, $m)) {
            $hints['illumination'] = (int) $m[1];
        }
        if (preg_match('/scene:(\d+)/i', $comment, $m)) {
            $hints['scene_id'] = (int) $m[1];
        }
        if (preg_match('/humanIn:(\d+)/i', $comment, $m)) {
            $hints['human_detected'] = ((int) $m[1]) > 0;
        }
        return $hints;
    }

    private function formatGpsUtc($dateStamp, $timeStamp): ?string
    {
        $timeStr = null;
        if (is_array($timeStamp) && count($timeStamp) >= 3) {
            $h = (int) round($this->gpsToFloat($timeStamp[0]));
            $m = (int) round($this->gpsToFloat($timeStamp[1]));
            $s = (int) round($this->gpsToFloat($timeStamp[2]));
            $timeStr = sprintf('%02d:%02d:%02d', $h, $m, $s);
        }
        $dateStr = is_string($dateStamp) ? str_replace(':', '-', trim($dateStamp)) : null;

        if ($dateStr && $timeStr) {
            return "{$dateStr} {$timeStr}Z";
        }
        if ($timeStr) {
            return "{$timeStr}Z";
        }
        return $dateStr ?: null;
    }

    private function sanitizeExifValue($value)
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $clean = $this->sanitizeExifValue($v);
                if ($clean !== null) {
                    $out[$k] = $clean;
                }
            }
            return $out;
        }
        if (is_string($value)) {
            $clean = str_replace("\x00", '', $value);
            if (! mb_check_encoding($clean, 'UTF-8')) {
                $clean = preg_replace('/[^\x20-\x7E]/', '', $clean) ?? '';
            }
            return trim($clean);
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        return null;
    }

    private function getGpsValue($coordinate, $ref): ?float
    {
        if (! is_array($coordinate)) {
            return null;
        }

        $degrees = count($coordinate) > 0 ? $this->gpsToFloat($coordinate[0]) : 0.0;
        $minutes = count($coordinate) > 1 ? $this->gpsToFloat($coordinate[1]) : 0.0;
        $seconds = count($coordinate) > 2 ? $this->gpsToFloat($coordinate[2]) : 0.0;

        $flip = ($ref === 'W' || $ref === 'S') ? -1.0 : 1.0;

        return ($degrees + $minutes / 60.0 + $seconds / 3600.0) * $flip;
    }

    private function gpsToFloat($coordPart): float
    {
        $parts = explode('/', (string) $coordPart);
        if (count($parts) <= 0) {
            return 0.0;
        }
        if (count($parts) === 1) {
            return (float) $parts[0];
        }
        $den = (float) $parts[1];

        return $den == 0.0 ? 0.0 : ((float) $parts[0] / $den);
    }
}
