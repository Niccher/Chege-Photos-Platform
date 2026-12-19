<?php

namespace App\Commands;

use App\Models\PhotoModel;
use App\Services\GcpStorageService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ProcessPendingMedia extends BaseCommand
{
    protected $group       = 'Storage';
    protected $name        = 'media:process-pending';
    protected $description = 'Calculates missing SHA-256 hashes and mirrors pending media to Google Cloud Storage.';
    protected $usage       = 'media:process-pending [--id=<id>] [--limit=<limit>]';
    protected $options     = [
        '--id'    => 'Specific photo ID to process',
        '--limit' => 'Maximum number of records to process (default 25)',
    ];

    public function run(array $params)
    {
        $startTime      = microtime(true);
        $photoModel     = new PhotoModel();
        $storageService = new \App\Services\Storage\StorageManager();
        $storageReady   = $storageService->isConfigured();
        $gcpService     = new GcpStorageService();
        $gcpReady       = $gcpService->isConfigured();

        $targetId = $params['id'] ?? CLI::getOption('id');
        $limit    = (int) ($params['limit'] ?? CLI::getOption('limit') ?? 25);

        if ($targetId) {
            $photos = $photoModel->where('id', (int) $targetId)->findAll();
        } else {
            // Find photos missing SHA-256, missing dimensions/thumbnail/EXIF (chunked uploads), or missing GCP sync
            $photos = $photoModel
                ->groupStart()
                    ->where('file_hash IS NULL', null, false)
                    ->orWhere('file_hash', '')
                    ->orWhere('width IS NULL', null, false)
                    ->orGroupStart()
                        ->where('exif_data IS NULL', null, false)
                        ->notLike('mime_type', 'video/', 'after')
                    ->groupEnd()
                    ->orWhere('gcp_synced', 0)
                    ->orWhere('gcp_synced IS NULL', null, false)
                ->groupEnd()
                ->where('deleted_at IS NULL', null, false)
                ->orderBy('id', 'DESC')
                ->findAll($limit);
        }

        if (empty($photos)) {
            CLI::write('No pending media items to process.', 'green');
            return EXIT_SUCCESS;
        }

        CLI::write(sprintf('Processing %d pending media item(s)...', count($photos)), 'cyan');

        $processedHashes = 0;
        $processedThumbs = 0;
        $syncedGcp       = 0;

        foreach ($photos as $photo) {
            $photoId  = (int) $photo['id'];
            $relPath  = ltrim($photo['path'], '/');
            $fullPath = is_file(FCPATH . $relPath) ? FCPATH . $relPath : WRITEPATH . $relPath;
            $hasLocalFile = file_exists($fullPath);

            // Stateless MinIO path: chunked uploads live only in MinIO until hydrated to ephemeral /tmp
            if (! $hasLocalFile) {
                $mimeType = (string) ($photo['mime_type'] ?? '');
                $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
                $isVideoFile = str_starts_with($mimeType, 'video/') || in_array($ext, ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi'], true);
                $needsHash = empty($photo['file_hash']);
                $needsThumbOrDims = empty($photo['width']) || (! empty($photo['thumbnail_path']) && $storageReady && ! $storageService->objectExists(ltrim((string) $photo['thumbnail_path'], '/')));
                $needsMetadata = ! $isVideoFile && empty($photo['exif_data']);

                if ($storageReady && ($photo['storage_driver'] ?? '') === 'minio' && ($needsHash || $needsThumbOrDims || $needsMetadata)) {
                    $updates = $storageService->withTempObject($relPath, function (string $tmpPath) use ($photo, $storageService, $needsHash, $needsThumbOrDims, $needsMetadata, &$processedHashes, &$processedThumbs) {
                        $itemUpdates = [];

                        if ($needsHash) {
                            $hash = hash_file('sha256', $tmpPath);
                            if ($hash) {
                                $itemUpdates['file_hash'] = $hash;
                                $processedHashes++;
                            }
                        }

                        if ($needsMetadata) {
                            $meta = (new \App\Services\MetadataService())->extractFromFile($tmpPath);
                            if (is_array($meta)) {
                                $itemUpdates['exif_data'] = ! empty($meta['exif']) ? $meta['exif'] : '{}';
                                if ($meta['lat'] !== null && ($photo['latitude'] === null || $photo['latitude'] === '')) {
                                    $itemUpdates['latitude'] = $meta['lat'];
                                }
                                if ($meta['lng'] !== null && ($photo['longitude'] === null || $photo['longitude'] === '')) {
                                    $itemUpdates['longitude'] = $meta['lng'];
                                }
                                if (! empty($meta['taken_at'])) {
                                    $itemUpdates['taken_at'] = $meta['taken_at'];
                                }
                            } else {
                                $itemUpdates['exif_data'] = '{}';
                            }
                        }

                        if ($needsThumbOrDims) {
                            $mimeType = (string) ($photo['mime_type'] ?? '');
                            $ext = strtolower(pathinfo($tmpPath, PATHINFO_EXTENSION));
                            $isVideo = str_starts_with($mimeType, 'video/') || in_array($ext, ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi'], true);
                            $isHeic = in_array($ext, ['heic', 'heif'], true) || str_contains($mimeType, 'heic') || str_contains($mimeType, 'heif');
                            $thumbRel = ltrim((string) ($photo['thumbnail_path'] ?? ''), '/');
                            $thumbTmp = rtrim(sys_get_temp_dir(), '/') . '/chege_thumb_' . bin2hex(random_bytes(8)) . '.jpg';

                            try {
                                $imageInfo = null;
                                if ($isVideo) {
                                    \App\Controllers\Photos::generateVideoThumbnail($tmpPath, $thumbTmp);
                                    if (file_exists($thumbTmp) && filesize($thumbTmp) > 0) {
                                        $imageInfo = @getimagesize($thumbTmp);
                                    }
                                } elseif ($isHeic) {
                                    $heicJpg = rtrim(sys_get_temp_dir(), '/') . '/chege_heic_' . bin2hex(random_bytes(8)) . '.jpg';
                                    @exec(sprintf('heif-convert %s %s 2>&1', escapeshellarg($tmpPath), escapeshellarg($heicJpg)));
                                    if (file_exists($heicJpg) && filesize($heicJpg) > 0) {
                                        $imageInfo = @getimagesize($heicJpg);
                                        try {
                                            \Config\Services::image()->withFile($heicJpg)->resize(400, 400, true, 'height')->save($thumbTmp);
                                        } catch (\Throwable $e) {
                                            @copy($heicJpg, $thumbTmp);
                                        }
                                        @unlink($heicJpg);
                                    }
                                } else {
                                    $imageInfo = @getimagesize($tmpPath);
                                    try {
                                        \Config\Services::image()->withFile($tmpPath)->resize(400, 400, true, 'height')->save($thumbTmp);
                                    } catch (\Throwable $e) {
                                        @copy($tmpPath, $thumbTmp);
                                    }
                                }

                                if ($imageInfo) {
                                    $itemUpdates['width'] = $imageInfo[0];
                                    $itemUpdates['height'] = $imageInfo[1];
                                } else {
                                    // Mark dimensions as 0 so we don't loop forever on undecodable files
                                    $itemUpdates['width'] = 0;
                                    $itemUpdates['height'] = 0;
                                }

                                if ($thumbRel !== '' && file_exists($thumbTmp) && filesize($thumbTmp) > 0) {
                                    $thumbMime = str_ends_with(strtolower($thumbRel), '.webp') ? 'image/webp' : 'image/jpeg';
                                    $thumbRes = $storageService->uploadFile($thumbTmp, $thumbRel, $thumbMime);
                                    if (! empty($thumbRes['success'])) {
                                        $processedThumbs++;
                                    }
                                }
                            } finally {
                                if (file_exists($thumbTmp)) {
                                    @unlink($thumbTmp);
                                }
                            }
                        }

                        return $itemUpdates;
                    });

                    if (is_array($updates) && ! empty($updates)) {
                        $photoModel->update($photoId, $updates);
                        if (isset($updates['latitude']) || isset($updates['longitude'])) {
                            try {
                                cache()->delete('sidebar_counts_' . (int) ($photo['user_id'] ?? 0));
                            } catch (\Throwable $e) {
                            }
                        }
                        CLI::write("Photo #{$photoId}: Processed stateless MinIO media (hash/metadata/thumbnail/dimensions).", 'green');
                    }
                    continue;
                }

                CLI::write("Photo #{$photoId}: Local file not found at {$fullPath}", 'yellow');
                continue;
            }

            $updates = [];

            // 1. Calculate SHA-256 if missing
            if (empty($photo['file_hash'])) {
                $hash = hash_file('sha256', $fullPath);
                if ($hash) {
                    $updates['file_hash'] = $hash;
                    $processedHashes++;
                    CLI::write("Photo #{$photoId}: SHA-256 calculated ({$hash})", 'green');
                }
            }

            // 2. Sync to Primary Storage (MinIO / S3)
            if ($storageReady) {
                $s3Res = $storageService->uploadFile($fullPath, $relPath, $photo['mime_type'] ?? null);
                if (! empty($s3Res['success'])) {
                    $driver = env('STORAGE_DRIVER') ?: 'minio';
                    $updates['storage_driver'] = $driver;
                    if (! empty($photo['thumbnail_path'])) {
                        $thumbRel  = ltrim($photo['thumbnail_path'], '/');
                        $thumbFull = FCPATH . $thumbRel;
                        if (file_exists($thumbFull)) {
                            $thumbMime = str_ends_with(strtolower($thumbRel), '.webp') ? 'image/webp' : 'image/jpeg';
                            $storageService->uploadFile($thumbFull, $thumbRel, $thumbMime);
                        }
                    }
                    CLI::write("Photo #{$photoId}: Synced to Primary Storage ({$driver})", 'green');
                }
            }

            // 3. Mirror to GCP if not yet synced
            if ($gcpReady && (empty($photo['gcp_synced']) || (int) $photo['gcp_synced'] === 0)) {
                $res = $gcpService->uploadFile($fullPath, $relPath, $photo['mime_type'] ?? null);
                if (! empty($res['success'])) {
                    $updates['storage_driver'] = 'hybrid';
                    $updates['gcp_synced']     = 1;
                    $updates['gcp_synced_at']  = date('Y-m-d H:i:s');
                    $syncedGcp++;
                    CLI::write("Photo #{$photoId}: Mirrored to Google Cloud Storage", 'green');

                    // Mirror thumbnail if present
                    if (! empty($photo['thumbnail_path'])) {
                        $thumbRel  = ltrim($photo['thumbnail_path'], '/');
                        $thumbFull = FCPATH . $thumbRel;
                        if (file_exists($thumbFull)) {
                            $gcpService->uploadFile($thumbFull, $thumbRel, 'image/jpeg');
                        }
                    }
                } else {
                    CLI::write("Photo #{$photoId}: GCP upload failed - " . ($res['error'] ?? 'Unknown error'), 'red');
                }
            }

            if (! empty($updates)) {
                $photoModel->update($photoId, $updates);
            }
        }

        $duration  = round(microtime(true) - $startTime, 2);
        $outputMsg = sprintf(
            'Processed %d item(s): %d SHA hashes computed, %d mirrored to GCP in %ss.',
            count($photos),
            $processedHashes,
            $syncedGcp,
            $duration
        );

        CLI::write($outputMsg, 'green');

        try {
            $db = \Config\Database::connect();
            $db->table('sys_cron_logs')->insert([
                'job_name'         => 'media:process-pending',
                'status'           => 'success',
                'output'           => $outputMsg,
                'duration_seconds' => $duration,
                'executed_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {}

        return EXIT_SUCCESS;
    }
}
