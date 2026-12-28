<?php
/**
 * Loader file .env ringan tanpa dependensi eksternal (Composer-free).
 * Variabel environment yang sudah diset di sistem/server tidak akan ditimpa.
 */

declare(strict_types=1);

if (!function_exists('load_dotenv')) {
    function load_dotenv(string $filePath): void
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $sepPos = strpos($line, '=');
            if ($sepPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $sepPos));
            $val = trim(substr($line, $sepPos + 1));

            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                continue;
            }

            $len = strlen($val);
            if ($len >= 2 && (
                ($val[0] === '"' && $val[$len - 1] === '"') ||
                ($val[0] === "'" && $val[$len - 1] === "'")
            )) {
                $quote = $val[0];
                $val = substr($val, 1, -1);
                if ($quote === '"') {
                    $val = str_replace(['\\n', '\\r', '\\t', '\\"', '\\\\'], ["\n", "\r", "\t", '"', '\\'], $val);
                }
            } else {
                // Hapus komentar inline (# ...) di luar tanda kutip
                $hashPos = strpos($val, ' #');
                if ($hashPos !== false) {
                    $val = rtrim(substr($val, 0, $hashPos));
                }
            }

            // Prioritaskan environment server asli jika sudah diset
            if (getenv($key) === false && !array_key_exists($key, $_ENV) && !array_key_exists($key, $_SERVER)) {
                putenv($key . '=' . $val);
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
            }
        }
    }
}

if (!function_exists('env_value')) {
    function env_value(string $key, ?string $default = null): ?string
    {
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        if (array_key_exists($key, $_ENV)) {
            return (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return (string) $_SERVER[$key];
        }
        return $default;
    }
}

load_dotenv(dirname(__DIR__) . '/.env');
