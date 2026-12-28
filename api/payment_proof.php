<?php
/**
 * GET /api/payment_proof.php
 * Proxy aman untuk menyajikan gambar bukti pembayaran dari uploads/payments/.
 *
 * Akses diizinkan HANYA untuk:
 *   1. Admin yang sedang login (?order_id=<id>)
 *   2. Pelanggan pemilik pesanan (?code=<order_code>&phone=<no_wa>)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

$orderId   = (int) ($_GET['order_id'] ?? 0);
$orderCode = strtoupper(trim((string) ($_GET['code'] ?? '')));
$phoneNorm = normalize_wa_phone((string) ($_GET['phone'] ?? ''));

try {
    $pdo = get_db();
    $row = null;

    if ($orderId > 0) {
        if (!is_admin_logged_in()) {
            http_response_code(401);
            exit('Akses admin diperlukan.');
        }
        $stmt = $pdo->prepare('SELECT payment_proof FROM orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch() ?: null;
    } elseif ($orderCode !== '' && is_valid_wa_phone($phoneNorm)) {
        $stmt = $pdo->prepare(
            'SELECT payment_proof
             FROM orders
             WHERE order_code = :code AND customer_phone_norm = :phone
             LIMIT 1'
        );
        $stmt->execute([
            ':code'  => $orderCode,
            ':phone' => $phoneNorm,
        ]);
        $row = $stmt->fetch() ?: null;
    } else {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    if (!$row || empty($row['payment_proof'])) {
        http_response_code(404);
        exit('Bukti pembayaran tidak ditemukan.');
    }

    $uploadsRoot = realpath(dirname(__DIR__) . '/uploads/payments');
    if ($uploadsRoot === false) {
        http_response_code(404);
        exit('Direktori bukti pembayaran tidak ditemukan.');
    }

    // Pastikan nama file hanya basename aman di dalam uploads/payments/
    $fileName = basename((string) $row['payment_proof']);
    $fullPath = realpath($uploadsRoot . DIRECTORY_SEPARATOR . $fileName);

    if ($fullPath === false || !str_starts_with($fullPath, $uploadsRoot . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
        http_response_code(404);
        exit('File bukti pembayaran tidak ditemukan.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($fullPath);
    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!in_array($mime, $allowedMimes, true)) {
        http_response_code(415);
        exit('Format file tidak valid.');
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($fullPath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Content-Disposition: inline; filename="' . $fileName . '"');
    readfile($fullPath);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    exit('Gagal memuat bukti pembayaran.');
}
