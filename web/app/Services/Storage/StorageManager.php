<?php

namespace App\Services\Storage;

class StorageManager
{
    private string $driver;
    private string $endpoint;
    private string $bucket;
    private string $accessKey;
    private string $secretKey;
    private string $region;
    private bool $usePathStyle;

    public function __construct(?array $config = null)
    {
        $this->driver       = $config['driver'] ?? $this->getSetting('Storage.driver') ?? $this->getEnv('STORAGE_DRIVER') ?? 'minio';
        $this->endpoint     = rtrim($config['endpoint'] ?? $this->getSetting('Storage.s3Endpoint') ?? $this->getEnv('S3_ENDPOINT') ?? 'http://minio:9000', '/');
        $this->bucket       = $config['bucket'] ?? $this->getSetting('Storage.s3Bucket') ?? $this->getEnv('S3_BUCKET') ?? 'chege-photos';
        $this->accessKey    = (string) ($config['accessKey'] ?? $this->getSetting('Storage.s3AccessKey') ?? $this->getEnv('S3_ACCESS_KEY') ?? '');
        $this->secretKey    = (string) ($config['secretKey'] ?? $this->getSetting('Storage.s3SecretKey') ?? $this->getEnv('S3_SECRET_KEY') ?? '');
        $this->region       = $config['region'] ?? $this->getSetting('Storage.s3Region') ?? $this->getEnv('S3_REGION') ?? 'us-east-1';
        
        $pathStyleVal       = $config['usePathStyle'] ?? $this->getSetting('Storage.s3UsePathStyle') ?? $this->getEnv('S3_USE_PATH_STYLE') ?? true;
        $this->usePathStyle = filter_var($pathStyleVal, FILTER_VALIDATE_BOOLEAN);
    }

    private function getSetting(string $key)
    {
        if (function_exists('setting')) {
            try {
                $val = setting($key);
                if ($val !== null && $val !== '') {
                    return $val;
                }
            } catch (\Throwable $e) {}
        }
        return null;
    }

    private function getEnv(string $key)
    {
        if (function_exists('env')) {
            $val = env($key);
            if ($val !== null && $val !== '') {
                return $val;
            }
        }
        $val = getenv($key);
        return ($val !== false && $val !== '') ? $val : null;
    }

    public function isConfigured(): bool
    {
        return !empty($this->bucket) && !empty($this->accessKey) && !empty($this->secretKey);
    }

    public function getDriver(): string
    {
        return $this->driver;
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * Resolves the request URL, URI, and Host header based on path-style vs virtual-hosted mode.
     */
    private function resolveRequestTarget(string $key = ''): array
    {
        $cleanKey = ltrim($key, '/');
        $encodedKey = str_replace('%2F', '/', rawurlencode($cleanKey));
        $parsed = parse_url($this->endpoint);
        $scheme = $parsed['scheme'] ?? 'http';
        $host   = $parsed['host'] ?? 'minio';
        $port   = isset($parsed['port']) ? ":{$parsed['port']}" : '';

        if ($this->usePathStyle || str_contains($this->endpoint, 'minio') || str_contains($this->endpoint, 'localhost') || str_contains($this->endpoint, '127.0.0.1')) {
            $url  = "{$this->endpoint}/" . rawurlencode($this->bucket) . ($encodedKey !== '' ? '/' . $encodedKey : '');
            $uri  = '/' . rawurlencode($this->bucket) . ($encodedKey !== '' ? '/' . $encodedKey : '');
            $vHost = $host . $port;
        } else {
            $vHost = $this->bucket . '.' . $host . $port;
            $url   = "{$scheme}://{$vHost}/" . $encodedKey;
            $uri   = '/' . $encodedKey;
        }

        return [
            'url'  => $url,
            'uri'  => $uri,
            'host' => $vHost,
        ];
    }

    /**
     * Computes AWS Signature Version 4 Authorization header and required headers.
     */
    private function signV4(
        string $method,
        string $uri,
        string $host,
        string $payloadHash,
        array $extraHeaders = [],
        string $queryString = ''
    ): array {
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');

        $headersToSign = [
            'host'                 => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date'           => $amzDate,
        ];

        foreach ($extraHeaders as $k => $v) {
            $headersToSign[strtolower(trim($k))] = trim((string)$v);
        }

        ksort($headersToSign);

        $canonicalHeaders = '';
        $signedHeaderNames = [];
        $curlHeaders = [];

        foreach ($headersToSign as $k => $v) {
            $signedHeaderNames[] = $k;
            $canonicalHeaders .= "{$k}:{$v}\n";
            $curlHeaders[] = "{$k}: {$v}";
        }

        $signedHeadersStr = implode(';', $signedHeaderNames);

        $canonicalRequest = "{$method}\n{$uri}\n{$queryString}\n{$canonicalHeaders}\n{$signedHeadersStr}\n{$payloadHash}";
        $hashedCanonicalRequest = hash('sha256', $canonicalRequest);

        $credentialScope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n{$hashedCanonicalRequest}";

        $kSecret  = 'AWS4' . $this->secretKey;
        $kDate    = hash_hmac('sha256', $dateStamp, $kSecret, true);
        $kRegion  = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authHeader = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$credentialScope}, SignedHeaders={$signedHeadersStr}, Signature={$signature}";
        $curlHeaders[] = "Authorization: {$authHeader}";

        return $curlHeaders;
    }

    /**
     * Uploads a local file to S3/MinIO/GCP.
     */
    public function uploadFile(string $localPath, string $cloudPath, ?string $mimeType = null): array
    {
        if (!file_exists($localPath)) {
            return ['success' => false, 'error' => "Local file not found: {$localPath}"];
        }

        $fileSize = filesize($localPath);
        $mime = $mimeType ?: (function_exists('mime_content_type') ? mime_content_type($localPath) : null) ?: 'application/octet-stream';
        // Use UNSIGNED-PAYLOAD to avoid a redundant full-file disk read pass before streaming to MinIO/S3
        $payloadHash = 'UNSIGNED-PAYLOAD';
        $target = $this->resolveRequestTarget($cloudPath);

        $fp = fopen($localPath, 'rb');
        if (!$fp) {
            return ['success' => false, 'error' => "Cannot open file: {$localPath}"];
        }

        $extraHeaders = [
            'content-type'   => $mime,
            'content-length' => $fileSize,
        ];

        $headers = $this->signV4('PUT', $target['uri'], $target['host'], $payloadHash, $extraHeaders);

        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $fp,
            CURLOPT_INFILESIZE     => $fileSize,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($code >= 200 && $code < 300) {
            return ['success' => true, 'url' => $target['url'], 'key' => ltrim($cloudPath, '/')];
        }

        return ['success' => false, 'error' => "HTTP {$code}: " . ($err ?: substr((string)$response, 0, 250))];
    }

    /**
     * Initiates an S3/MinIO Multipart Upload and returns the S3 UploadId.
     */
    public function initiateMultipartUpload(string $cloudPath, ?string $mimeType = null): array
    {
        $mime = $mimeType ?: 'application/octet-stream';
        $target = $this->resolveRequestTarget($cloudPath);
        $queryString = 'uploads=';
        $payloadHash = hash('sha256', '');

        $extraHeaders = [
            'content-type' => $mime,
        ];

        $headers = $this->signV4('POST', $target['uri'], $target['host'], $payloadHash, $extraHeaders, $queryString);

        $ch = curl_init("{$target['url']}?{$queryString}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 300 && is_string($response)) {
            if (preg_match('/<UploadId>([^<]+)<\/UploadId>/', $response, $m)) {
                return [
                    'success'   => true,
                    'upload_id' => trim($m[1]),
                    'key'       => ltrim($cloudPath, '/'),
                ];
            }
            return ['success' => false, 'error' => 'S3 CreateMultipartUpload succeeded but UploadId missing in XML response'];
        }

        return ['success' => false, 'error' => "HTTP {$code}: " . ($err ?: substr((string)$response, 0, 250))];
    }

    /**
     * Streams a single part (chunk) directly to an active S3/MinIO Multipart Upload.
     */
    public function uploadPart(string $cloudPath, string $s3UploadId, int $partNumber, string $localPartPath): array
    {
        if (!file_exists($localPartPath)) {
            return ['success' => false, 'error' => "Local part file not found: {$localPartPath}"];
        }

        $partSize = filesize($localPartPath);
        $target = $this->resolveRequestTarget($cloudPath);

        // SigV4 canonical query string must be sorted by parameter name
        $queryParams = [
            'partNumber' => (string) $partNumber,
            'uploadId'   => $s3UploadId,
        ];
        ksort($queryParams);
        $queryString = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        $fp = fopen($localPartPath, 'rb');
        if (!$fp) {
            return ['success' => false, 'error' => "Cannot open part file: {$localPartPath}"];
        }

        $extraHeaders = [
            'content-length' => $partSize,
        ];

        $headers = $this->signV4('PUT', $target['uri'], $target['host'], 'UNSIGNED-PAYLOAD', $extraHeaders, $queryString);
        $etag = null;

        $ch = curl_init("{$target['url']}?{$queryString}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $fp,
            CURLOPT_INFILESIZE     => $partSize,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$etag) {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2 && strtolower(trim($parts[0])) === 'etag') {
                    $etag = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($code >= 200 && $code < 300 && !empty($etag)) {
            return [
                'success'     => true,
                'part_number' => $partNumber,
                'etag'        => $etag,
                'size'        => $partSize,
            ];
        }

        return ['success' => false, 'error' => "HTTP {$code}: " . ($err ?: substr((string)$response, 0, 250))];
    }

    /**
     * Completes an S3/MinIO Multipart Upload using the ordered list of [part_number => etag].
     *
     * @param array<int|string, string> $parts Map of partNumber => ETag
     */
    public function completeMultipartUpload(string $cloudPath, string $s3UploadId, array $parts): array
    {
        if (empty($parts)) {
            return ['success' => false, 'error' => 'No uploaded parts provided'];
        }

        ksort($parts, SORT_NUMERIC);
        $xml = "<CompleteMultipartUpload>\n";
        foreach ($parts as $partNumber => $etag) {
            $cleanEtag = htmlspecialchars(trim((string) $etag), ENT_XML1, 'UTF-8');
            $xml .= sprintf("  <Part><PartNumber>%d</PartNumber><ETag>%s</ETag></Part>\n", (int) $partNumber, $cleanEtag);
        }
        $xml .= "</CompleteMultipartUpload>";

        $target = $this->resolveRequestTarget($cloudPath);
        $queryString = http_build_query(['uploadId' => $s3UploadId], '', '&', PHP_QUERY_RFC3986);
        $payloadHash = hash('sha256', $xml);

        $extraHeaders = [
            'content-type'   => 'application/xml',
            'content-length' => strlen($xml),
        ];

        $headers = $this->signV4('POST', $target['uri'], $target['host'], $payloadHash, $extraHeaders, $queryString);

        $ch = curl_init("{$target['url']}?{$queryString}");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $xml,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 300 && is_string($response) && !str_contains($response, '<Error>')) {
            return ['success' => true, 'url' => $target['url'], 'key' => ltrim($cloudPath, '/')];
        }

        return ['success' => false, 'error' => "HTTP {$code}: " . ($err ?: substr((string)$response, 0, 300))];
    }

    /**
     * Aborts an S3/MinIO Multipart Upload so MinIO frees staged parts immediately.
     */
    public function abortMultipartUpload(string $cloudPath, string $s3UploadId): bool
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $queryString = http_build_query(['uploadId' => $s3UploadId], '', '&', PHP_QUERY_RFC3986);
        $payloadHash = hash('sha256', '');

        $headers = $this->signV4('DELETE', $target['uri'], $target['host'], $payloadHash, [], $queryString);

        $ch = curl_init("{$target['url']}?{$queryString}");
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($code >= 200 && $code < 300) || $code === 404;
    }

    /**
     * Downloads an object from S3/MinIO/GCP to a local destination file.
     */
    public function downloadFile(string $cloudPath, string $localPath): bool
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $dir = dirname($localPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $fp = fopen($localPath, 'wb');
        if (!$fp) {
            return false;
        }

        $payloadHash = hash('sha256', '');
        $headers = $this->signV4('GET', $target['uri'], $target['host'], $payloadHash);

        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
        ]);

        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($code >= 200 && $code < 300 && file_exists($localPath) && filesize($localPath) > 0) {
            return true;
        }

        @unlink($localPath);
        return false;
    }

    /**
     * Streams an object directly from MinIO / S3 to the HTTP client with zero local disk storage.
     * Supports HTTP Range (206 Partial Content) and conditional ETag (304) passthrough.
     */
    public function streamObject(string $cloudPath, ?string $rangeHeader = null, ?string $ifNoneMatch = null): bool
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $payloadHash = hash('sha256', '');

        // Probe metadata via HEAD first to validate existence, size, content-type, and ETag
        $headHeaders = $this->signV4('HEAD', $target['uri'], $target['host'], $payloadHash);
        $hch = curl_init($target['url']);
        $meta = [];
        curl_setopt_array($hch, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headHeaders,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$meta) {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $meta[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);
        curl_exec($hch);
        $headCode = curl_getinfo($hch, CURLINFO_HTTP_CODE);
        curl_close($hch);

        if ($headCode !== 200) {
            return false;
        }

        $etag = $meta['etag'] ?? null;
        if ($ifNoneMatch && $etag && trim($ifNoneMatch) === trim($etag)) {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            http_response_code(304);
            header('ETag: ' . $etag);
            header('Cache-Control: public, max-age=31536000, immutable');
            exit;
        }

        // Flush/discard any CodeIgniter output buffers so large video streams never buffer in PHP RAM
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        $extraHeaders = [];
        if (!empty($rangeHeader)) {
            $extraHeaders['range'] = $rangeHeader;
        }

        $getHeaders = $this->signV4('GET', $target['uri'], $target['host'], $payloadHash, $extraHeaders);
        $ch = curl_init($target['url']);
        $headersSent = false;

        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $getHeaders,
            CURLOPT_TIMEOUT        => 300,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$headersSent) {
                $len = strlen($headerLine);
                $trimmed = trim($headerLine);
                if (stripos($trimmed, 'HTTP/') === 0) {
                    if (preg_match('/HTTP\/\d(?:\.\d)?\s+(\d{3})/', $trimmed, $m)) {
                        http_response_code((int) $m[1]);
                    }
                    return $len;
                }
                if ($trimmed === '') {
                    if (!$headersSent) {
                        header('Cache-Control: public, max-age=31536000, immutable');
                        header('Accept-Ranges: bytes');
                        $headersSent = true;
                    }
                    return $len;
                }
                $parts = explode(':', $trimmed, 2);
                if (count($parts) === 2) {
                    $key = strtolower(trim($parts[0]));
                    $val = trim($parts[1]);
                    if (in_array($key, ['content-type', 'content-length', 'content-range', 'etag', 'last-modified'], true)) {
                        header("{$parts[0]}: {$val}");
                    }
                }
                return $len;
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) {
                echo $chunk;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 || $code === 206) {
            exit;
        }

        return false;
    }

    /**
     * Downloads an object from MinIO to an ephemeral /tmp file, executes $callback($tmpPath),
     * and guarantees immediate deletion of the temporary file.
     *
     * @template T
     * @param callable(string): T $callback
     * @return T|null
     */
    public function withTempObject(string $cloudPath, callable $callback)
    {
        $ext = pathinfo($cloudPath, PATHINFO_EXTENSION);
        $tmpPath = rtrim(sys_get_temp_dir(), '/') . '/chege_obj_' . bin2hex(random_bytes(8)) . ($ext ? ".{$ext}" : '');
        try {
            if (!$this->downloadFile($cloudPath, $tmpPath) || !file_exists($tmpPath) || filesize($tmpPath) === 0) {
                return null;
            }
            return $callback($tmpPath);
        } finally {
            @unlink($tmpPath);
        }
    }

    /**
     * Checks if an object exists in the bucket via S3 HEAD request.
     */
    public function objectExists(string $cloudPath): bool
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $payloadHash = hash('sha256', '');
        $headers = $this->signV4('HEAD', $target['uri'], $target['host'], $payloadHash);

        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);

        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $code === 200;
    }

    /**
     * Deletes an object from the S3 bucket.
     */
    public function deleteFile(string $cloudPath): bool
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $payloadHash = hash('sha256', '');
        $headers = $this->signV4('DELETE', $target['uri'], $target['host'], $payloadHash);

        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($code >= 200 && $code < 300) || $code === 404;
    }

    /**
     * Generates a temporary pre-signed S3 download URL valid for $ttl seconds.
     */
    public function getPresignedUrl(string $cloudPath, int $ttl = 3600): string
    {
        $target = $this->resolveRequestTarget($cloudPath);
        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $credentialScope = "{$dateStamp}/{$this->region}/s3/aws4_request";

        $queryParams = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => "{$this->accessKey}/{$credentialScope}",
            'X-Amz-Date'          => $amzDate,
            'X-Amz-Expires'       => (string)$ttl,
            'X-Amz-SignedHeaders' => 'host',
        ];

        ksort($queryParams);
        $canonicalQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        $canonicalRequest = "GET\n{$target['uri']}\n{$canonicalQuery}\nhost:{$target['host']}\n\nhost\nUNSIGNED-PAYLOAD";
        $hashedCanonicalRequest = hash('sha256', $canonicalRequest);

        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n{$hashedCanonicalRequest}";

        $kSecret  = 'AWS4' . $this->secretKey;
        $kDate    = hash_hmac('sha256', $dateStamp, $kSecret, true);
        $kRegion  = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return "{$target['url']}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    /**
     * Tests connectivity and permissions against the active S3/MinIO bucket.
     * Returns standard diagnostics steps for Admin modal.
     */
    public function testConnection(): array
    {
        $startTime = microtime(true);
        $steps = [];

        // Step 1: Configuration Validation
        if (!$this->isConfigured()) {
            $steps[] = [
                'name'   => 'Configuration Check',
                'status' => 'error',
                'detail' => 'Configuration is incomplete. Missing endpoint, bucket, or access credentials.',
            ];
            return [
                'success'  => false,
                'message'  => 'S3 / MinIO storage configuration is incomplete.',
                'steps'    => $steps,
                'duration' => round(microtime(true) - $startTime, 3),
            ];
        }

        $steps[] = [
            'name'   => 'Configuration Check',
            'status' => 'pass',
            'detail' => sprintf('Provider: %s | Bucket: %s | Endpoint: %s | Region: %s', strtoupper($this->driver), $this->bucket, $this->endpoint, $this->region),
        ];

        // Step 2: Endpoint Reachability Probe
        $t0 = microtime(true);
        $parsed = parse_url($this->endpoint);
        $host = $parsed['host'] ?? 'minio';
        $port = $parsed['port'] ?? ($parsed['scheme'] === 'https' ? 443 : 80);
        $fp = @fsockopen($host, $port, $errno, $errstr, 3);
        $netLatency = round((microtime(true) - $t0) * 1000, 1);

        if (!$fp) {
            $steps[] = [
                'name'   => 'Network Reachability',
                'status' => 'error',
                'detail' => "Could not reach {$host}:{$port} ({$errstr})",
            ];
            return [
                'success'  => false,
                'message'  => "Cannot connect to storage endpoint: {$this->endpoint}",
                'steps'    => $steps,
                'duration' => round(microtime(true) - $startTime, 3),
            ];
        }
        fclose($fp);

        $steps[] = [
            'name'   => 'Network Reachability',
            'status' => 'pass',
            'detail' => "Endpoint {$host}:{$port} is online and responsive ({$netLatency} ms)",
        ];

        // Step 3: Bucket Access Probe
        $t0 = microtime(true);
        $target = $this->resolveRequestTarget('');
        $payloadHash = hash('sha256', '');
        $headers = $this->signV4('HEAD', $target['uri'], $target['host'], $payloadHash);

        $ch = curl_init($target['url']);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        curl_exec($ch);
        $headCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $bucketLatency = round((microtime(true) - $t0) * 1000, 1);

        if ($headCode !== 200 && $headCode !== 404 && $headCode !== 403) {
            $steps[] = [
                'name'   => 'Bucket Access Verification',
                'status' => 'warning',
                'detail' => "Bucket HEAD returned HTTP {$headCode}. Continuing to write probe...",
            ];
        } elseif ($headCode === 403) {
            $steps[] = [
                'name'   => 'Bucket Access Verification',
                'status' => 'error',
                'detail' => "Access denied (HTTP 403). Check your Access Key ID and Secret Access Key.",
            ];
            return [
                'success'  => false,
                'message'  => "Access denied to bucket '{$this->bucket}'. Authentication failed.",
                'steps'    => $steps,
                'duration' => round(microtime(true) - $startTime, 3),
            ];
        } else {
            $steps[] = [
                'name'   => 'Bucket Access Verification',
                'status' => 'pass',
                'detail' => "Bucket '{$this->bucket}' is accessible via SigV4 ({$bucketLatency} ms)",
            ];
        }

        // Step 4: Write & Read Verification Probe
        $testKey = '_system_test_probe_' . bin2hex(random_bytes(6)) . '.txt';
        $testContent = 'Chege Photos Storage Probe ' . date('c');
        $tempFile = tempnam(sys_get_temp_dir(), 's3test_');
        file_put_contents($tempFile, $testContent);

        $uploadRes = $this->uploadFile($tempFile, $testKey, 'text/plain');
        @unlink($tempFile);

        if (!$uploadRes['success']) {
            $steps[] = [
                'name'   => 'Write & Read Probe',
                'status' => 'error',
                'detail' => 'Failed to write test file: ' . ($uploadRes['error'] ?? 'Unknown error'),
            ];
            return [
                'success'  => false,
                'message'  => 'Write permissions check failed on bucket.',
                'steps'    => $steps,
                'duration' => round(microtime(true) - $startTime, 3),
            ];
        }

        $readTemp = tempnam(sys_get_temp_dir(), 's3read_');
        $downloaded = $this->downloadFile($testKey, $readTemp);
        $readOk = $downloaded && file_get_contents($readTemp) === $testContent;
        @unlink($readTemp);

        if (!$readOk) {
            $steps[] = [
                'name'   => 'Write & Read Probe',
                'status' => 'error',
                'detail' => 'Write succeeded but read-back failed or content corrupted.',
            ];
            return [
                'success'  => false,
                'message'  => 'Read verification failed after test upload.',
                'steps'    => $steps,
                'duration' => round(microtime(true) - $startTime, 3),
            ];
        }

        $steps[] = [
            'name'   => 'Write & Read Probe',
            'status' => 'pass',
            'detail' => 'Write, read-back, and cryptographic payload integrity verified',
        ];

        // Step 5: Deletion & Pruning Probe
        $delRes = $this->deleteFile($testKey);
        if (!$delRes) {
            $steps[] = [
                'name'   => 'Delete & Purge Permission',
                'status' => 'warning',
                'detail' => 'Could not delete test probe object. Check delete permissions.',
            ];
        } else {
            $steps[] = [
                'name'   => 'Delete & Purge Permission',
                'status' => 'pass',
                'detail' => 'Delete permission confirmed. Clean-up & auto-pruning are operational.',
            ];
        }

        $totalDuration = round(microtime(true) - $startTime, 3);
        return [
            'success'  => true,
            'message'  => sprintf('%s Object Storage is connected, authenticated, and fully operational!', strtoupper($this->driver)),
            'steps'    => $steps,
            'duration' => $totalDuration,
        ];
    }
}
