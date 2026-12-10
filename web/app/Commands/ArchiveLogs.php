<?php

namespace App\Commands;

use App\Services\Storage\StorageManager;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ArchiveLogs extends BaseCommand
{
    protected $group       = 'System';
    protected $name        = 'logs:archive';
    protected $description = 'Compresses completed daily application logs and archives them to MinIO (chege-backups/logs/).';
    protected $usage       = 'logs:archive [--keep-local-days=7]';

    public function run(array $params)
    {
        $startTime     = microtime(true);
        $keepLocalDays = 7;

        foreach ($params as $p) {
            if (strpos((string) $p, '--keep-local-days=') === 0) {
                $keepLocalDays = max(1, (int) substr((string) $p, strlen('--keep-local-days=')));
            }
        }

        $backupsBucket = env('S3_BACKUPS_BUCKET') ?: getenv('S3_BACKUPS_BUCKET') ?: 'chege-backups';
        $storage       = new StorageManager(['bucket' => $backupsBucket]);

        if (! $storage->isConfigured()) {
            CLI::write('MinIO backup storage is not configured; skipping log archive.', 'yellow');

            return EXIT_SUCCESS;
        }

        $logDir = rtrim(WRITEPATH, '/') . '/logs';
        if (! is_dir($logDir)) {
            CLI::write('Log directory does not exist; nothing to archive.', 'yellow');

            return EXIT_SUCCESS;
        }

        $todayFile  = 'log-' . date('Y-m-d') . '.log';
        $cutoffTime = time() - ($keepLocalDays * 86400);
        $files      = glob($logDir . '/log-*.log') ?: [];

        $archived = 0;
        $pruned   = 0;
        $failed   = 0;

        foreach ($files as $filePath) {
            $baseName = basename($filePath);

            // Never archive or remove today's actively written log file
            if ($baseName === $todayFile || ! is_file($filePath) || filesize($filePath) === 0) {
                continue;
            }

            // Parse YYYY-MM-DD from log-YYYY-MM-DD.log for structured MinIO key
            if (preg_match('/^log-(\d{4})-(\d{2})-(\d{2})\.log$/', $baseName, $m)) {
                $objectKey = "logs/web/{$m[1]}/{$m[2]}/{$baseName}.gz";
            } else {
                $objectKey = 'logs/web/' . date('Y/m') . '/' . $baseName . '.gz';
            }

            $tmpGz = rtrim(sys_get_temp_dir(), '/') . '/chege_log_' . bin2hex(random_bytes(6)) . '.log.gz';
            try {
                if (! $this->gzipFile($filePath, $tmpGz)) {
                    $failed++;
                    log_message('warning', "[logs:archive] Failed to gzip {$baseName}");
                    continue;
                }

                $res = $storage->uploadFile($tmpGz, $objectKey, 'application/gzip');
                if (! empty($res['success'])) {
                    $archived++;
                    if ((int) @filemtime($filePath) < $cutoffTime) {
                        if (@unlink($filePath)) {
                            $pruned++;
                        }
                    }
                } else {
                    $failed++;
                    log_message('warning', "[logs:archive] MinIO upload failed for {$baseName}: " . ($res['error'] ?? 'unknown'));
                }
            } finally {
                @unlink($tmpGz);
            }
        }

        $duration  = round(microtime(true) - $startTime, 3);
        $outputMsg = sprintf(
            'Log archive completed in %ss: archived=%d, pruned_local=%d, failed=%d (bucket=%s, keep_local_days=%d).',
            $duration,
            $archived,
            $pruned,
            $failed,
            $backupsBucket,
            $keepLocalDays
        );

        try {
            $db = \Config\Database::connect();
            $db->table('sys_cron_logs')->insert([
                'job_name'         => 'logs:archive',
                'status'           => $failed === 0 ? 'success' : 'warning',
                'output'           => $outputMsg,
                'duration_seconds' => $duration,
                'run_at'           => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            log_message('warning', '[logs:archive] Failed recording cron log: ' . $e->getMessage());
        }

        CLI::write($outputMsg, $failed === 0 ? 'green' : 'yellow');

        return $failed === 0 ? EXIT_SUCCESS : EXIT_ERROR;
    }

    private function gzipFile(string $srcPath, string $destGzPath): bool
    {
        $in = @fopen($srcPath, 'rb');
        if (! $in) {
            return false;
        }
        $out = @gzopen($destGzPath, 'wb9');
        if (! $out) {
            fclose($in);

            return false;
        }

        try {
            while (! feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    return false;
                }
                if ($chunk !== '') {
                    gzwrite($out, $chunk);
                }
            }
        } finally {
            fclose($in);
            gzclose($out);
        }

        return is_file($destGzPath) && filesize($destGzPath) > 0;
    }
}
