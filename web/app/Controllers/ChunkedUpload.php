<?php

namespace App\Controllers;

use App\Models\AlbumModel;
use App\Models\AlbumPhotoModel;
use App\Models\PhotoModel;
use App\Services\Storage\StorageManager;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Resumable, chunked upload controller backed by S3/MinIO Multipart Upload.
 *
 * Keeps peak PHP-FPM RAM and ephemeral /tmp usage bounded to a single chunk
 * (default 8 MB) per active worker, eliminating Caddy 300s timeouts, worker
 * pinning, and quota race conditions across concurrent multi-user uploads.
 */
class ChunkedUpload extends BaseController
{
    private const MIN_S3_PART_BYTES = 5242880;   // 5 MB (S3/MinIO multipart minimum)
    private const MAX_S3_PART_BYTES = 33554432;  // 32 MB safety cap for hobby-box RAM
    private const DEFAULT_CHUNK_BYTES = 8388608; // 8 MB
    private const DEFAULT_THRESHOLD_BYTES = 10485760; // 10 MB
    private const DEFAULT_TTL_SEC = 86400;       // 24 hours
    private const MAX_S3_PARTS = 10000;

    /**
     * Returns configured chunk size clamped to S3-safe [5 MB, 32 MB] bounds.
     */
    public static function getConfiguredChunkSizeBytes(): int
    {
        $raw = (int) (env('UPLOAD_CHUNK_SIZE_BYTES') ?: getenv('UPLOAD_CHUNK_SIZE_BYTES') ?: self::DEFAULT_CHUNK_BYTES);
        return max(self::MIN_S3_PART_BYTES, min(self::MAX_S3_PART_BYTES, $raw));
    }

    /**
     * Returns configured file size threshold above which clients use chunked uploads.
     */
    public static function getConfiguredThresholdBytes(): int
    {
        $raw = (int) (env('UPLOAD_CHUNK_THRESHOLD_BYTES') ?: getenv('UPLOAD_CHUNK_THRESHOLD_BYTES') ?: self::DEFAULT_THRESHOLD_BYTES);
        return max(self::MIN_S3_PART_BYTES, $raw);
    }

    public static function getMaxConcurrentPerUser(): int
    {
        $raw = (int) (env('UPLOAD_MAX_CONCURRENT_PER_USER') ?: getenv('UPLOAD_MAX_CONCURRENT_PER_USER') ?: 2);
        return max(1, min(6, $raw));
    }

    private function getSessionTtl(): int
    {
        $raw = (int) (env('UPLOAD_SESSION_TTL_SEC') ?: getenv('UPLOAD_SESSION_TTL_SEC') ?: self::DEFAULT_TTL_SEC);
        return max(3600, $raw);
    }

    /**
     * Step 1: POST /api/v1/uploads/init | POST /uploads/init
     * Validates auth, extension, max size, deduplication, and atomic storage quota,
     * then initiates an S3/MinIO Multipart Upload.
     */
    public function init(): ResponseInterface
    {
        $userId = auth()->id();
        if (! $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Unauthorized'])->setStatusCode(401);
        }

        // Release PHP session lock immediately so parallel uploads and browsing are never blocked
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $input = $this->readInputPayload();
        $filename = trim((string) ($input['filename'] ?? ''));
        $size = (int) ($input['size'] ?? 0);
        $mimeType = trim((string) ($input['mime_type'] ?? 'application/octet-stream'));
        $sha256 = strtolower(trim((string) ($input['sha256'] ?? '')));
        $requestedChunkSize = (int) ($input['chunk_size'] ?? 0);
        $deviceId = $input['device_id'] ?? null;
        $deviceUuid = $input['device_uuid'] ?? ($this->request->getHeaderLine('X-Device-UUID') ?: null);
        $albumId = isset($input['album_id']) && $input['album_id'] !== '' ? (int) $input['album_id'] : null;

        if ($filename === '' || $size <= 0) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Valid filename and positive size are required.',
            ])->setStatusCode(400);
        }

        // Enforce maximum upload size from database setting
        $configuredMaxMb = (int) (setting('App.maxUploadSizeMb') ?: 500);
        $maxUploadBytes = $configuredMaxMb * 1024 * 1024;
        if ($size > $maxUploadBytes) {
            $actual = round($size / 1024 / 1024, 1);
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => "File exceeds the configured {$configuredMaxMb} MB limit ({$actual} MB).",
            ])->setStatusCode(400);
        }

        // Enforce allowed extensions from database setting
        $rawExts = setting('App.allowedExtensions') ?: 'jpg,jpeg,png,webp,heic,tiff,mp4,mov,m4v,webm,mkv,avi';
        $allowedExts = array_map('trim', explode(',', strtolower($rawExts)));
        $fileExt = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($fileExt === '' || ! in_array($fileExt, $allowedExts, true)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => "File extension .{$fileExt} is not permitted. Allowed: " . implode(', ', $allowedExts),
            ])->setStatusCode(400);
        }

        // Validate album ownership if an album_id was supplied
        if ($albumId !== null) {
            $albumModel = new AlbumModel();
            $album = $albumModel->where('id', $albumId)->where('user_id', $userId)->first();
            if (! $album) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Target album not found or not owned by user.',
                ])->setStatusCode(403);
            }
        }

        $photoModel = new PhotoModel();

        // Fast-path SHA-256 deduplication before uploading any bytes
        if ($sha256 !== '' && preg_match('/^[a-f0-9]{64}$/', $sha256)) {
            $existing = $photoModel->where('file_hash', $sha256)->where('user_id', $userId)->first();
            if ($existing) {
                return $this->response->setJSON([
                    'status'       => 'success',
                    'message'      => 'File already exists.',
                    'id'           => (int) $existing['id'],
                    'is_duplicate' => true,
                ]);
            }
        } else {
            $sha256 = '';
        }

        // Enforce storage quota including currently reserved in-flight uploads
        $quotaBytes = (float) (setting('App.storageLimit') ?? 1073741824);
        $enforcement = setting('App.quotaEnforcement') ?? 'strict';
        if ($quotaBytes > 0 && $enforcement === 'strict') {
            $userTotalBytes = (float) ($photoModel->where('user_id', $userId)->selectSum('size')->first()['size'] ?? 0);
            $reservedBytes = (float) $this->getUserReservedBytes((int) $userId);
            if ($userTotalBytes + $reservedBytes + $size > $quotaBytes) {
                $quotaFormatted = ($quotaBytes >= 1073741824)
                    ? round($quotaBytes / 1024 / 1024 / 1024, 1) . ' GB'
                    : round($quotaBytes / 1024 / 1024, 1) . ' MB';
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => "Upload rejected: Storage quota limit ({$quotaFormatted}) reached.",
                ])->setStatusCode(403);
            }
        }

        $defaultChunk = self::getConfiguredChunkSizeBytes();
        $chunkSize = $requestedChunkSize > 0
            ? max(self::MIN_S3_PART_BYTES, min(self::MAX_S3_PART_BYTES, $requestedChunkSize))
            : $defaultChunk;

        $totalParts = (int) ceil($size / $chunkSize);
        if ($totalParts < 1 || $totalParts > self::MAX_S3_PARTS) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => "File requires {$totalParts} parts, exceeding S3 maximum of " . self::MAX_S3_PARTS . '.',
            ])->setStatusCode(400);
        }

        $uploadId = bin2hex(random_bytes(16));
        $yearMonth = date('Y/m');
        $subDir = "users/{$userId}/{$yearMonth}";
        $newName = time() . '_' . bin2hex(random_bytes(10)) . '.' . $fileExt;
        $isVideo = str_starts_with(strtolower($mimeType), 'video/') || in_array($fileExt, ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi'], true);
        $isHeic = in_array($fileExt, ['heic', 'heif'], true) || str_contains(strtolower($mimeType), 'heic') || str_contains(strtolower($mimeType), 'heif');
        $thumbName = ($isVideo || $isHeic) ? (pathinfo($newName, PATHINFO_FILENAME) . '.jpg') : $newName;

        $cloudUploadKey = "uploads/{$subDir}/{$newName}";
        $cloudThumbKey = "thumbnails/{$subDir}/{$thumbName}";

        $storage = new StorageManager();
        $useMinio = $storage->isConfigured();
        $s3UploadId = null;

        if ($useMinio) {
            $initRes = $storage->initiateMultipartUpload($cloudUploadKey, $mimeType);
            if (empty($initRes['success']) || empty($initRes['upload_id'])) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Failed to initiate object storage multipart upload: ' . ($initRes['error'] ?? 'Unknown error'),
                ])->setStatusCode(502);
            }
            $s3UploadId = $initRes['upload_id'];
        } else {
            $partsDir = $this->getLocalPartsDir($uploadId);
            if (! is_dir($partsDir)) {
                @mkdir($partsDir, 0775, true);
            }
        }

        $sessionData = [
            'upload_id'       => $uploadId,
            'user_id'         => (int) $userId,
            's3_upload_id'    => $s3UploadId,
            'use_minio'       => $useMinio,
            'filename'        => $newName,
            'original_name'   => $filename,
            'ext'             => $fileExt,
            'is_video'        => $isVideo,
            'mime_type'       => $mimeType,
            'size'            => $size,
            'sha256'          => $sha256,
            'chunk_size'      => $chunkSize,
            'total_parts'     => $totalParts,
            'cloud_key'       => $cloudUploadKey,
            'cloud_thumb_key' => $cloudThumbKey,
            'sub_dir'         => $subDir,
            'device_id'       => $deviceId,
            'device_uuid'     => $deviceUuid,
            'album_id'        => $albumId,
            'created_at'      => time(),
        ];

        $this->saveSession($uploadId, $sessionData);
        $this->reserveUserBytes((int) $userId, $uploadId, $size);

        return $this->response->setJSON([
            'status'      => 'success',
            'upload_id'   => $uploadId,
            'chunk_size'  => $chunkSize,
            'total_parts' => $totalParts,
            'expires_in'  => $this->getSessionTtl(),
        ]);
    }

    /**
     * Step 2: PUT|POST /api/v1/uploads/{uploadId}/part/{partNumber}
     * Streams a single chunk (<= chunk_size) to MinIO UploadPart and records its ETag.
     */
    public function uploadPart(string $uploadId, int $partNumber): ResponseInterface
    {
        $userId = auth()->id();
        if (! $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Unauthorized'])->setStatusCode(401);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $session = $this->loadSession($uploadId);
        if (! $session || (int) ($session['user_id'] ?? 0) !== (int) $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Upload session not found or expired.'])->setStatusCode(404);
        }

        $totalParts = (int) $session['total_parts'];
        if ($partNumber < 1 || $partNumber > $totalParts) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => "Invalid part_number {$partNumber}; expected 1..{$totalParts}.",
            ])->setStatusCode(400);
        }

        $maxPartBytes = (int) $session['chunk_size'] + 4096;
        $tmpPartPath = rtrim(sys_get_temp_dir(), '/') . "/chege_part_{$uploadId}_{$partNumber}_" . bin2hex(random_bytes(4));

        try {
            $written = $this->writeIncomingPartToFile($tmpPartPath, $maxPartBytes);
            if ($written <= 0) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Empty chunk payload received.',
                ])->setStatusCode(400);
            }
            if ($written > $maxPartBytes) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => "Chunk exceeds negotiated chunk_size ({$session['chunk_size']} bytes).",
                ])->setStatusCode(413);
            }

            if (! empty($session['use_minio'])) {
                $storage = new StorageManager();
                $res = $storage->uploadPart(
                    (string) $session['cloud_key'],
                    (string) $session['s3_upload_id'],
                    $partNumber,
                    $tmpPartPath
                );
                if (empty($res['success'])) {
                    return $this->response->setJSON([
                        'status'  => 'error',
                        'message' => 'Failed to store chunk in object storage: ' . ($res['error'] ?? 'Unknown error'),
                    ])->setStatusCode(502);
                }
                $etag = (string) $res['etag'];
            } else {
                $destPart = $this->getLocalPartsDir($uploadId) . "/part_{$partNumber}";
                if (! @rename($tmpPartPath, $destPart)) {
                    @copy($tmpPartPath, $destPart);
                }
                $etag = '"' . md5_file($destPart) . '"';
            }

            $this->savePartEtag($uploadId, $partNumber, $etag);
            $uploadedParts = array_map('intval', array_keys($this->loadPartEtags($uploadId)));
            sort($uploadedParts);

            return $this->response->setJSON([
                'status'         => 'success',
                'part_number'    => $partNumber,
                'etag'           => $etag,
                'bytes'          => $written,
                'uploaded_parts' => $uploadedParts,
            ]);
        } finally {
            if (file_exists($tmpPartPath)) {
                @unlink($tmpPartPath);
            }
        }
    }

    /**
     * GET /api/v1/uploads/{uploadId}/status
     * Returns which part numbers have already been persisted so clients can resume after drops.
     */
    public function status(string $uploadId): ResponseInterface
    {
        $userId = auth()->id();
        if (! $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Unauthorized'])->setStatusCode(401);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $session = $this->loadSession($uploadId);
        if (! $session || (int) ($session['user_id'] ?? 0) !== (int) $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Upload session not found or expired.'])->setStatusCode(404);
        }

        $uploadedParts = array_map('intval', array_keys($this->loadPartEtags($uploadId)));
        sort($uploadedParts);

        return $this->response->setJSON([
            'status'         => 'success',
            'upload_id'      => $uploadId,
            'chunk_size'     => (int) $session['chunk_size'],
            'total_parts'    => (int) $session['total_parts'],
            'uploaded_parts' => $uploadedParts,
        ]);
    }

    /**
     * Step 3: POST /api/v1/uploads/{uploadId}/complete
     * Finalizes S3 Multipart Upload, inserts tbl_photos, releases quota reservation,
     * enqueues ML scan to Redis, and dispatches single-instance media:process-pending
     * for async thumbnail + EXIF + SHA-256 generation.
     */
    public function complete(string $uploadId): ResponseInterface
    {
        $userId = auth()->id();
        if (! $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Unauthorized'])->setStatusCode(401);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $session = $this->loadSession($uploadId);
        if (! $session || (int) ($session['user_id'] ?? 0) !== (int) $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Upload session not found or expired.'])->setStatusCode(404);
        }

        $parts = $this->loadPartEtags($uploadId);
        $totalParts = (int) $session['total_parts'];
        $missing = [];
        for ($i = 1; $i <= $totalParts; $i++) {
            if (! isset($parts[$i]) && ! isset($parts[(string) $i])) {
                $missing[] = $i;
            }
        }

        if (! empty($missing)) {
            return $this->response->setJSON([
                'status'        => 'error',
                'message'       => 'Cannot complete upload: missing part(s).',
                'missing_parts' => $missing,
            ])->setStatusCode(400);
        }

        $useMinio = ! empty($session['use_minio']);
        if ($useMinio) {
            $storage = new StorageManager();
            $completeRes = $storage->completeMultipartUpload(
                (string) $session['cloud_key'],
                (string) $session['s3_upload_id'],
                $parts
            );
            if (empty($completeRes['success'])) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Failed to finalize multipart upload: ' . ($completeRes['error'] ?? 'Unknown error'),
                ])->setStatusCode(502);
            }
        } else {
            $targetDir = FCPATH . "uploads/{$session['sub_dir']}";
            if (! is_dir($targetDir)) {
                @mkdir($targetDir, 0775, true);
            }
            $destFile = "{$targetDir}/{$session['filename']}";
            $out = fopen($destFile, 'wb');
            if (! $out) {
                return $this->response->setJSON(['status' => 'error', 'message' => 'Unable to assemble local file.'])->setStatusCode(500);
            }
            $partsDir = $this->getLocalPartsDir($uploadId);
            for ($i = 1; $i <= $totalParts; $i++) {
                $in = fopen("{$partsDir}/part_{$i}", 'rb');
                if ($in) {
                    stream_copy_to_stream($in, $out);
                    fclose($in);
                }
                @unlink("{$partsDir}/part_{$i}");
            }
            fclose($out);
            @rmdir($partsDir);
        }

        $deviceUuid = $session['device_uuid'] ?? null;
        $uploadSource = ! empty($deviceUuid) ? 'android' : 'webapp';
        $isVideo = ! empty($session['is_video']);

        $photoModel = new PhotoModel();
        $photoId = (int) $photoModel->insert([
            'user_id'        => (int) $userId,
            'device_id'      => $session['device_id'] ?? null,
            'device_uuid'    => $deviceUuid,
            'upload_source'  => $uploadSource,
            'filename'       => $session['filename'],
            'path'           => $session['cloud_key'],
            'mime_type'      => $session['mime_type'],
            'width'          => null,
            'height'         => null,
            'size'           => (int) $session['size'],
            'storage_driver' => $useMinio ? 'minio' : 'local',
            'gcp_synced'     => 0,
            'gcp_synced_at'  => null,
            'file_hash'      => ! empty($session['sha256']) ? $session['sha256'] : null,
            'taken_at'       => date('Y-m-d H:i:s'),
            'thumbnail_path' => $session['cloud_thumb_key'],
            'latitude'       => null,
            'longitude'      => null,
            'exif_data'      => null,
        ]);

        // Attach to album if requested
        if ($photoId > 0 && ! empty($session['album_id'])) {
            try {
                $albumPhotoModel = new AlbumPhotoModel();
                $albumPhotoModel->ignore(true)->insert([
                    'album_id' => (int) $session['album_id'],
                    'photo_id' => $photoId,
                ]);
            } catch (\Throwable $e) {
                log_message('warning', "Failed to attach chunked photo {$photoId} to album {$session['album_id']}: " . $e->getMessage());
            }
        }

        // Release quota reservation and clean up session keys
        $this->releaseUserBytes((int) $userId, $uploadId);
        $this->deleteSession($uploadId);

        // Clear sidebar counts cache
        try {
            cache()->delete('sidebar_counts_' . $userId);
        } catch (\Throwable $e) {
        }

        // Enqueue durable ML scan directly to Redis (<1ms) and trigger single-instance background thumbnail/SHA-256 worker
        if ($photoId > 0) {
            helper('audit');
            $szMb = round(((int) ($session['size'] ?? 0)) / 1048576, 1);
            log_token_activity('UPLOADED', 'Uploaded ' . ($session['filename'] ?? "media #{$photoId}") . " ({$szMb} MB)", (int) $userId);
            helper('ml');
            if (function_exists('enqueue_ml_photo_scan')) {
                enqueue_ml_photo_scan($photoId, $isVideo, rtrim(base_url(), '/'));
            }
            $this->dispatchBackgroundMediaProcessing($photoId);
        }

        return $this->response->setJSON([
            'status'  => 'success',
            'message' => 'Upload completed (processing thumbnail and metadata in background).',
            'id'      => $photoId,
        ])->setStatusCode(201);
    }

    /**
     * DELETE /api/v1/uploads/{uploadId}
     * Aborts an in-progress multipart upload and immediately frees MinIO parts & quota.
     */
    public function abort(string $uploadId): ResponseInterface
    {
        $userId = auth()->id();
        if (! $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Unauthorized'])->setStatusCode(401);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $session = $this->loadSession($uploadId);
        if (! $session || (int) ($session['user_id'] ?? 0) !== (int) $userId) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Upload session not found.'])->setStatusCode(404);
        }

        if (! empty($session['use_minio']) && ! empty($session['s3_upload_id'])) {
            $storage = new StorageManager();
            $storage->abortMultipartUpload((string) $session['cloud_key'], (string) $session['s3_upload_id']);
        } else {
            $partsDir = $this->getLocalPartsDir($uploadId);
            if (is_dir($partsDir)) {
                foreach (glob("{$partsDir}/*") ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($partsDir);
            }
        }

        $this->releaseUserBytes((int) $userId, $uploadId);
        $this->deleteSession($uploadId);

        return $this->response->setJSON([
            'status'  => 'success',
            'message' => 'Upload session aborted.',
        ]);
    }

    // ── Internal helpers ──────────────────────────────────────────────────────

    private function readInputPayload(): array
    {
        $contentType = strtolower($this->request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/json')) {
            $json = $this->request->getJSON(true);
            if (is_array($json)) {
                return $json;
            }
        }
        return (array) $this->request->getPost();
    }

    private function writeIncomingPartToFile(string $destPath, int $maxBytes): int
    {
        // Support multipart/form-data ('file' field) as well as raw binary PUT body
        $uploaded = $this->request->getFile('file');
        if ($uploaded !== null && $uploaded->isValid()) {
            $size = (int) $uploaded->getSize();
            if ($size > $maxBytes) {
                return $size;
            }
            $uploaded->move(dirname($destPath), basename($destPath), true);
            return file_exists($destPath) ? (int) filesize($destPath) : 0;
        }

        $in = fopen('php://input', 'rb');
        $out = fopen($destPath, 'wb');
        if (! $in || ! $out) {
            if ($in) {
                fclose($in);
            }
            if ($out) {
                fclose($out);
            }
            return 0;
        }

        $total = 0;
        while (! feof($in)) {
            $buf = fread($in, 65536);
            if ($buf === false || $buf === '') {
                break;
            }
            $len = strlen($buf);
            $total += $len;
            if ($total > $maxBytes) {
                break;
            }
            fwrite($out, $buf);
        }

        fclose($in);
        fclose($out);
        return $total;
    }

    private function dispatchBackgroundMediaProcessing(int $photoId): void
    {
        try {
            // Single-instance guard so only 1 ffmpeg/GD worker runs at a time on a hobby server
            $running = @shell_exec('pgrep -f "media:process-pending" 2>/dev/null');
            if (! empty(trim((string) $running))) {
                return;
            }

            $spark = escapeshellarg(ROOTPATH . 'spark');
            $cmd = "php {$spark} media:process-pending --limit=50 > /dev/null 2>&1 &";
            if (function_exists('exec')) {
                @exec($cmd);
            }
        } catch (\Throwable $e) {
            log_message('warning', "Failed to dispatch media:process-pending for photo {$photoId}: " . $e->getMessage());
        }
    }

    private function getLocalPartsDir(string $uploadId): string
    {
        return rtrim(WRITEPATH, '/') . '/cache/upload_parts/' . preg_replace('/[^a-f0-9]/', '', $uploadId);
    }

    private function connectRedis(): ?\Redis
    {
        if (! class_exists(\Redis::class)) {
            return null;
        }
        try {
            $host = (string) (env('REDIS_HOST') ?: getenv('REDIS_HOST') ?: 'redis');
            $port = (int) (env('REDIS_PORT') ?: getenv('REDIS_PORT') ?: 6379);
            $redis = new \Redis();
            if (! @$redis->connect($host, $port, 1.5)) {
                return null;
            }
            $pass = env('REDIS_PASSWORD') ?: getenv('REDIS_PASSWORD');
            if (! empty($pass)) {
                $redis->auth($pass);
            }
            return $redis;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getFileSessionPath(string $uploadId): string
    {
        $dir = rtrim(WRITEPATH, '/') . '/cache/upload_sessions';
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/' . preg_replace('/[^a-f0-9]/', '', $uploadId) . '.json';
    }

    private function saveSession(string $uploadId, array $data): void
    {
        $ttl = $this->getSessionTtl();
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $redis->setex("chege:upload:session:{$uploadId}", $ttl, json_encode($data));
                $redis->close();
                return;
            } catch (\Throwable $e) {
            }
        }
        @file_put_contents($this->getFileSessionPath($uploadId), json_encode(['meta' => $data, 'parts' => []]), LOCK_EX);
    }

    private function loadSession(string $uploadId): ?array
    {
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $raw = $redis->get("chege:upload:session:{$uploadId}");
                $redis->close();
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    return is_array($decoded) ? $decoded : null;
                }
            } catch (\Throwable $e) {
            }
        }
        $path = $this->getFileSessionPath($uploadId);
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            return is_array($decoded['meta'] ?? null) ? $decoded['meta'] : null;
        }
        return null;
    }

    private function savePartEtag(string $uploadId, int $partNumber, string $etag): void
    {
        $ttl = $this->getSessionTtl();
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $key = "chege:upload:parts:{$uploadId}";
                $redis->hSet($key, (string) $partNumber, $etag);
                $redis->expire($key, $ttl);
                $redis->close();
                return;
            } catch (\Throwable $e) {
            }
        }
        $path = $this->getFileSessionPath($uploadId);
        if (is_file($path)) {
            $fp = @fopen($path, 'c+b');
            if ($fp && flock($fp, LOCK_EX)) {
                $raw = stream_get_contents($fp);
                $decoded = json_decode((string) $raw, true) ?: [];
                $decoded['parts'][(string) $partNumber] = $etag;
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($decoded));
                fflush($fp);
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }
    }

    private function loadPartEtags(string $uploadId): array
    {
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $parts = $redis->hGetAll("chege:upload:parts:{$uploadId}");
                $redis->close();
                if (is_array($parts)) {
                    return $parts;
                }
            } catch (\Throwable $e) {
            }
        }
        $path = $this->getFileSessionPath($uploadId);
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            return is_array($decoded['parts'] ?? null) ? $decoded['parts'] : [];
        }
        return [];
    }

    private function deleteSession(string $uploadId): void
    {
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $redis->del(["chege:upload:session:{$uploadId}", "chege:upload:parts:{$uploadId}"]);
                $redis->close();
            } catch (\Throwable $e) {
            }
        }
        @unlink($this->getFileSessionPath($uploadId));
    }

    private function reserveUserBytes(int $userId, string $uploadId, int $bytes): void
    {
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $key = "chege:upload:reserved:{$userId}";
                $redis->hSet($key, $uploadId, (string) $bytes);
                $redis->expire($key, $this->getSessionTtl());
                $redis->close();
            } catch (\Throwable $e) {
            }
        }
    }

    private function releaseUserBytes(int $userId, string $uploadId): void
    {
        $redis = $this->connectRedis();
        if ($redis) {
            try {
                $redis->hDel("chege:upload:reserved:{$userId}", $uploadId);
                $redis->close();
            } catch (\Throwable $e) {
            }
        }
    }

    private function getUserReservedBytes(int $userId): int
    {
        $redis = $this->connectRedis();
        if (! $redis) {
            return 0;
        }
        try {
            $entries = $redis->hGetAll("chege:upload:reserved:{$userId}");
            $redis->close();
            if (! is_array($entries)) {
                return 0;
            }
            $sum = 0;
            foreach ($entries as $bytes) {
                $sum += (int) $bytes;
            }
            return $sum;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
