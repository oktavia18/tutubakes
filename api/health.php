<?php
/**
 * GET /tutubakes/api/health.php
 * Memeriksa status PHP dan koneksi database MySQL/MariaDB.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

$showDetails = (APP_ENV !== 'production' && APP_DEBUG) || is_admin_logged_in() || PHP_SAPI === 'cli';

try {
    $pdo = get_db();
    $stmt = $pdo->query('SELECT COUNT(*) AS total FROM products');
    $row = $stmt->fetch();

    if (!$showDetails) {
        json_response([
            'ok'        => true,
            'status'    => 'healthy',
            'timestamp' => date('c'),
        ]);
    }

    json_response([
        'ok'             => true,
        'status'         => 'healthy',
        'app'            => APP_NAME,
        'env'            => APP_ENV,
        'base_url'       => BASE_URL,
        'php_version'    => PHP_VERSION,
        'db_connected'   => true,
        'db_name'        => DB_NAME,
        'products_count' => (int) ($row['total'] ?? 0),
        'timestamp'      => date('c'),
    ]);
} catch (Throwable $e) {
    if (!$showDetails) {
        json_response([
            'ok'        => false,
            'status'    => 'unhealthy',
            'timestamp' => date('c'),
        ], 500);
    }

    json_response([
        'ok'           => false,
        'status'       => 'unhealthy',
        'app'          => APP_NAME,
        'php_version'  => PHP_VERSION,
        'db_connected' => false,
        'message'      => 'Gagal terhubung ke database. Pastikan MySQL berjalan dan schema.sql sudah diimpor.',
        'timestamp'    => date('c'),
    ], 500);
}
