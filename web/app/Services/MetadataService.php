<?php

namespace App\Services;

class MetadataService
{
    /**
     * Extract EXIF metadata, capture timestamp, and GPS coordinates from an image file.
     *
     * @return array{taken_at: ?string, lat: ?float, lng: ?float, exif: ?string}|null
     */
    public function extractFromFile(string $path): ?array
    {
        if (! function_exists('exif_read_data')) {
            return null;
        }

        $result = [
            'taken_at' => null,
            'lat'      => null,
            'lng'      => null,
            'exif'     => null,
        ];

        try {
            $exif = @exif_read_data($path, 'ANY_TAG', true, true);
            if (! $exif) {
                return $result;
            }

            // 1. Extract Date (try multiple fields)
            if (isset($exif['EXIF']['DateTimeOriginal'])) {
                $ts = strtotime((string) $exif['EXIF']['DateTimeOriginal']);
                if ($ts !== false) {
                    $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                }
            } elseif (isset($exif['EXIF']['DateTimeDigitized'])) {
                $ts = strtotime((string) $exif['EXIF']['DateTimeDigitized']);
                if ($ts !== false) {
                    $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                }
            } elseif (isset($exif['IFD0']['DateTime'])) {
                $ts = strtotime((string) $exif['IFD0']['DateTime']);
                if ($ts !== false) {
                    $result['taken_at'] = date('Y-m-d H:i:s', $ts);
                }
            } elseif (isset($exif['FILE']['FileDateTime'])) {
                $result['taken_at'] = date('Y-m-d H:i:s', (int) $exif['FILE']['FileDateTime']);
            }

            // 2. Extract GPS
            if (isset($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef'], $exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef'])) {
                $result['lat'] = $this->getGpsValue($exif['GPS']['GPSLatitude'], $exif['GPS']['GPSLatitudeRef']);
                $result['lng'] = $this->getGpsValue($exif['GPS']['GPSLongitude'], $exif['GPS']['GPSLongitudeRef']);
            }

            // 3. Store useful EXIF data as a JSON object
            $richExif = [];

            foreach (['Make', 'Model', 'Software', 'Artist', 'Copyright', 'Orientation', 'ImageDescription'] as $k) {
                if (! empty($exif['IFD0'][$k])) {
                    $richExif[$k] = $exif['IFD0'][$k];
                }
            }

            $exifFields = [
                'ExposureTime', 'FNumber', 'ISOSpeedRatings', 'FocalLength',
                'FocalLengthIn35mmFilm', 'ExposureBiasValue', 'MaxApertureValue',
                'MeteringMode', 'ExposureProgram', 'Flash', 'WhiteBalance',
                'DigitalZoomRatio', 'SceneCaptureType', 'Contrast', 'Saturation',
                'Sharpness', 'SubjectDistance', 'LightSource', 'ColorSpace',
                'ExposureMode', 'SensingMethod', 'FileSource', 'SceneType',
                'CustomRendered', 'GainControl',
            ];
            foreach ($exifFields as $k) {
                if (isset($exif['EXIF'][$k])) {
                    $richExif[$k] = $exif['EXIF'][$k];
                }
            }

            $gpsFields = [
                'GPSLatitudeRef', 'GPSLatitude', 'GPSLongitudeRef', 'GPSLongitude',
                'GPSAltitudeRef', 'GPSAltitude', 'GPSImgDirectionRef', 'GPSImgDirection',
                'GPSMapDatum', 'GPSSpeedRef', 'GPSSpeed', 'GPSTrackRef', 'GPSTrack',
            ];
            foreach ($gpsFields as $k) {
                if (isset($exif['GPS'][$k])) {
                    $richExif[$k] = $exif['GPS'][$k];
                }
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

            $result['exif'] = ! empty($richExif) ? json_encode($richExif) : null;
        } catch (\Throwable $e) {
            log_message('warning', 'EXIF extraction error: ' . $e->getMessage());
        }

        return $result;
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
