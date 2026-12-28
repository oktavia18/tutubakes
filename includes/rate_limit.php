<?php
/**
 * Rate limiter ringan berbasis file lokal (sliding window) tanpa dependensi eksternal.
 * Melindungi endpoint sensitif (login, checkout, tracking, upload, lokasi) dari brute-force & spam.
 */

declare(strict_types=1);

/**
 * Mendapatkan alamat IP klien (aman dari spoofing header proxy dasar).
 */
function rate_limit_client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    return $remote !== '' ? $remote : '127.0.0.1';
}

/**
 * Mengembalikan path file penyimpanan bucket rate limit.
 */
function rate_limit_storage_path(string $bucket, string $key): string
{
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'tutubakes_ratelimit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $hash = hash('sha256', $bucket . '|' . $key);
    return $dir . DIRECTORY_SEPARATOR . $hash . '.json';
}

/**
 * Memeriksa apakah bucket sudah melampaui batas tanpa mencatat percobaan baru.
 *
 * @return array{allowed: bool, remaining: int, retry_after: int}
 */
function rate_limit_check(string $bucket, string $key, int $maxAttempts, int $windowSeconds): array
{
    $now = time();
    $file = rate_limit_storage_path($bucket, $key);
    $timestamps = [];

    if (is_file($file) && is_readable($file)) {
        $raw = @file_get_contents($file);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ts) {
                    if (is_int($ts) && ($now - $ts) < $windowSeconds) {
                        $timestamps[] = $ts;
                    }
                }
            }
        }
    }

    $count = count($timestamps);
    if ($count >= $maxAttempts) {
        sort($timestamps);
        $oldest = $timestamps[0] ?? $now;
        $retryAfter = max(1, $windowSeconds - ($now - $oldest));
        return [
            'allowed'     => false,
            'remaining'   => 0,
            'retry_after' => $retryAfter,
        ];
    }

    return [
        'allowed'     => true,
        'remaining'   => max(0, $maxAttempts - $count),
        'retry_after' => 0,
    ];
}

/**
 * Memeriksa dan langsung mencatat 1 percobaan pada bucket (atomic file lock).
 *
 * @return array{allowed: bool, remaining: int, retry_after: int}
 */
function rate_limit_hit(string $bucket, string $key, int $maxAttempts, int $windowSeconds): array
{
    $now = time();
    $file = rate_limit_storage_path($bucket, $key);
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        // Fail-open jika direktori temp tidak bisa ditulis agar aplikasi tetap berjalan
        return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
        }

        $raw = stream_get_contents($fp);
        $timestamps = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $ts) {
                    if (is_int($ts) && ($now - $ts) < $windowSeconds) {
                        $timestamps[] = $ts;
                    }
                }
            }
        }

        if (count($timestamps) >= $maxAttempts) {
            sort($timestamps);
            $oldest = $timestamps[0] ?? $now;
            $retryAfter = max(1, $windowSeconds - ($now - $oldest));
            flock($fp, LOCK_UN);
            return [
                'allowed'     => false,
                'remaining'   => 0,
                'retry_after' => $retryAfter,
            ];
        }

        $timestamps[] = $now;
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($timestamps));
        fflush($fp);
        flock($fp, LOCK_UN);

        return [
            'allowed'     => true,
            'remaining'   => max(0, $maxAttempts - count($timestamps)),
            'retry_after' => 0,
        ];
    } finally {
        fclose($fp);
    }
}

/**
 * Menghapus catatan rate limit (misalnya setelah login admin berhasil).
 */
function rate_limit_clear(string $bucket, string $key): void
{
    $file = rate_limit_storage_path($bucket, $key);
    if (is_file($file)) {
        @unlink($file);
    }
}
