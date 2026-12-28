<?php
/**
 * Endpoint Notifikasi Real-Time Admin Tutu Bakes.
 * Wajib login admin ($_SESSION); mengembalikan 401 jika belum login.
 *
 * GET  ?since_id=<id>  -> daftar notifikasi terbaru, unread_count, new_items, pending_verify_count
 * POST (wajib CSRF):
 *   action=mark_read + id
 *   action=mark_all_read
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/db.php';

if (!is_admin_logged_in()) {
    json_response([
        'ok'      => false,
        'message' => 'Akses ditolak. Silakan login sebagai admin.',
    ], 401);
}

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = get_json_input();
    $token = $_POST['csrf_token']
        ?? $input['csrf_token']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? null;

    if (!csrf_verify(is_string($token) ? $token : null)) {
        json_response([
            'ok'      => false,
            'message' => 'Token CSRF tidak valid.',
        ], 403);
    }

    $action = trim((string) ($_POST['action'] ?? $input['action'] ?? ''));

    try {
        if ($action === 'mark_read') {
            $id = (int) ($_POST['id'] ?? $input['id'] ?? 0);
            if ($id <= 0) {
                json_response(['ok' => false, 'message' => 'ID notifikasi tidak valid.'], 422);
            }
            $upd = $pdo->prepare('UPDATE admin_notifications SET is_read = 1 WHERE id = :id');
            $upd->execute([':id' => $id]);
        } elseif ($action === 'mark_all_read') {
            $pdo->exec('UPDATE admin_notifications SET is_read = 1 WHERE is_read = 0');
        } else {
            json_response(['ok' => false, 'message' => 'Aksi tidak dikenali.'], 422);
        }

        $unread = (int) $pdo->query('SELECT COUNT(*) FROM admin_notifications WHERE is_read = 0')->fetchColumn();
        json_response([
            'ok'           => true,
            'unread_count' => $unread,
        ]);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'message' => 'Gagal memperbarui status notifikasi.'], 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$hasSince = isset($_GET['since_id']) && $_GET['since_id'] !== '';
$sinceId = $hasSince ? (int) $_GET['since_id'] : -1;

try {
    $unreadCount = (int) $pdo->query('SELECT COUNT(*) FROM admin_notifications WHERE is_read = 0')->fetchColumn();
    $latestId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM admin_notifications')->fetchColumn();
    $latestOrderId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM orders')->fetchColumn();
    $pendingVerifyCount = (int) $pdo->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'pending_verification'")->fetchColumn();

    $selectBase = '
        SELECT
            n.id, n.order_id, n.type, n.title, n.message, n.is_read, n.created_at,
            o.order_code, o.customer_name, o.total_amount, o.payment_method,
            o.payment_status, o.payment_proof, o.sender_name, o.status AS order_status
        FROM admin_notifications n
        LEFT JOIN orders o ON o.id = n.order_id
    ';

    $latestStmt = $pdo->query($selectBase . ' ORDER BY n.id DESC LIMIT 15');
    $latestRows = $latestStmt->fetchAll();

    $newRows = [];
    if ($sinceId >= 0) {
        $newStmt = $pdo->prepare($selectBase . ' WHERE n.id > :since_id ORDER BY n.id ASC LIMIT 20');
        $newStmt->execute([':since_id' => $sinceId]);
        $newRows = $newStmt->fetchAll();
    }

    $formatRow = static function (array $row): array {
        $payStatusKey = (string) ($row['payment_status'] ?? 'unpaid');
        $payStatusMeta = payment_status_meta($payStatusKey);
        return [
            'id'                   => (int) $row['id'],
            'order_id'             => $row['order_id'] !== null ? (int) $row['order_id'] : null,
            'order_code'           => $row['order_code'] !== null ? (string) $row['order_code'] : null,
            'customer_name'        => $row['customer_name'] !== null ? (string) $row['customer_name'] : null,
            'sender_name'          => $row['sender_name'] !== null ? (string) $row['sender_name'] : null,
            'total_amount'         => $row['total_amount'] !== null ? (int) $row['total_amount'] : 0,
            'formatted_total'      => $row['total_amount'] !== null ? format_rupiah((int) $row['total_amount']) : '',
            'payment_method'       => $row['payment_method'] !== null ? (string) $row['payment_method'] : null,
            'payment_status'       => $payStatusKey,
            'payment_status_label' => $payStatusMeta['label'],
            'payment_status_badge' => $payStatusMeta['badge'],
            'payment_proof_url'    => payment_proof_admin_url($row['payment_proof'] ?? null, (int) ($row['order_id'] ?? 0)),
            'type'                 => (string) $row['type'],
            'title'                => (string) $row['title'],
            'message'              => (string) $row['message'],
            'is_read'              => (int) $row['is_read'],
            'created_at'           => (string) $row['created_at'],
            'created_at_label'     => format_datetime_id((string) $row['created_at']),
        ];
    };

    json_response([
        'ok'                   => true,
        'unread_count'         => $unreadCount,
        'latest_id'            => $latestId,
        'latest_order_id'      => $latestOrderId,
        'pending_verify_count' => $pendingVerifyCount,
        'notifications'        => array_map($formatRow, $latestRows),
        'new_items'            => array_map($formatRow, $newRows),
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'      => false,
        'message' => 'Gagal memuat notifikasi admin.',
    ], 500);
}
