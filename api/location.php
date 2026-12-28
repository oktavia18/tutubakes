<?php
/**
 * Endpoint Share & Monitor Live Location Pengiriman Tutu Bakes.
 *
 * POST (pelanggan):
 *   { order_code, phone, lat, lng, active: 1|0 }
 *   Memperbarui titik lokasi GPS pengiriman pesanan secara real-time.
 *
 * GET:
 *   - Admin (session login): ?order_id=<id>
 *   - Pelanggan: ?order_code=<kode>&phone=<no_wa>
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../config/db.php';

function format_location_response(array $row): array
{
    $lat = $row['delivery_lat'] !== null ? (float) $row['delivery_lat'] : null;
    $lng = $row['delivery_lng'] !== null ? (float) $row['delivery_lng'] : null;
    $hasCoords = ($lat !== null && $lng !== null);
    $mapsUrl = $hasCoords
        ? sprintf('https://www.google.com/maps?q=%.7f,%.7f', $lat, $lng)
        : null;

    return [
        'ok'                       => true,
        'order_id'                 => (int) $row['id'],
        'order_code'               => (string) $row['order_code'],
        'customer_name'            => (string) $row['customer_name'],
        'delivery_address'         => $row['delivery_address'],
        'delivery_lat'             => $lat,
        'delivery_lng'             => $lng,
        'has_location'             => $hasCoords,
        'live_location_active'     => ((int) ($row['live_location_active'] ?? 0)) === 1,
        'location_updated_at'      => $row['location_updated_at'],
        'location_updated_label'   => $row['location_updated_at'] ? format_datetime_id((string) $row['location_updated_at']) : null,
        'maps_url'                 => $mapsUrl,
    ];
}

try {
    $pdo = get_db();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rl = rate_limit_hit('location_update', rate_limit_client_ip(), 60, 300);
        if (!$rl['allowed']) {
            header('Retry-After: ' . $rl['retry_after']);
            json_response(['ok' => false, 'message' => 'Terlalu banyak pembaruan lokasi. Coba lagi sebentar lagi.'], 429);
        }

        $input = get_json_input();
        if (empty($input) && !empty($_POST)) {
            $input = $_POST;
        }

        $orderCode = strtoupper(trim((string) ($input['order_code'] ?? '')));
        $phoneRaw  = trim((string) ($input['phone'] ?? ''));
        $phoneNorm = normalize_wa_phone($phoneRaw);
        $active    = !empty($input['active']) ? 1 : 0;

        if ($orderCode === '' || !is_valid_wa_phone($phoneNorm)) {
            json_response(['ok' => false, 'message' => 'Kode pesanan dan nomor WhatsApp tidak valid.'], 422);
        }

        $stmt = $pdo->prepare(
            'SELECT id, order_code, customer_name, delivery_address,
                    delivery_lat, delivery_lng, live_location_active, location_updated_at
             FROM orders
             WHERE order_code = :code AND customer_phone_norm = :phone
             LIMIT 1'
        );
        $stmt->execute([':code' => $orderCode, ':phone' => $phoneNorm]);
        $order = $stmt->fetch();

        if (!$order) {
            json_response(['ok' => false, 'message' => 'Pesanan tidak ditemukan.'], 404);
        }

        // Jika hanya menghentikan live sharing tanpa mengirim koordinat baru
        if ($active === 0 && !isset($input['lat'], $input['lng'])) {
            $upd = $pdo->prepare('UPDATE orders SET live_location_active = 0 WHERE id = :id');
            $upd->execute([':id' => (int) $order['id']]);
            $order['live_location_active'] = 0;
            json_response(format_location_response($order));
        }

        if (!isset($input['lat'], $input['lng']) || !is_numeric($input['lat']) || !is_numeric($input['lng'])) {
            json_response(['ok' => false, 'message' => 'Koordinat lokasi tidak valid.'], 422);
        }

        $lat = (float) $input['lat'];
        $lng = (float) $input['lng'];

        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            json_response(['ok' => false, 'message' => 'Koordinat berada di luar jangkauan valid.'], 422);
        }

        $upd = $pdo->prepare(
            'UPDATE orders
             SET delivery_lat = :lat,
                 delivery_lng = :lng,
                 live_location_active = :active,
                 location_updated_at = NOW()
             WHERE id = :id'
        );
        $upd->execute([
            ':lat'    => round($lat, 7),
            ':lng'    => round($lng, 7),
            ':active' => $active,
            ':id'     => (int) $order['id'],
        ]);

        $refetch = $pdo->prepare(
            'SELECT id, order_code, customer_name, delivery_address,
                    delivery_lat, delivery_lng, live_location_active, location_updated_at
             FROM orders WHERE id = :id LIMIT 1'
        );
        $refetch->execute([':id' => (int) $order['id']]);
        json_response(format_location_response($refetch->fetch() ?: $order));
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        json_response(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
    }

    $orderId   = (int) ($_GET['order_id'] ?? 0);
    $orderCode = strtoupper(trim((string) ($_GET['order_code'] ?? '')));
    $phoneNorm = normalize_wa_phone((string) ($_GET['phone'] ?? ''));

    if ($orderId > 0) {
        if (!is_admin_logged_in()) {
            json_response(['ok' => false, 'message' => 'Akses admin diperlukan.'], 401);
        }
        $stmt = $pdo->prepare(
            'SELECT id, order_code, customer_name, delivery_address,
                    delivery_lat, delivery_lng, live_location_active, location_updated_at
             FROM orders WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $orderId]);
    } elseif ($orderCode !== '' && is_valid_wa_phone($phoneNorm)) {
        $stmt = $pdo->prepare(
            'SELECT id, order_code, customer_name, delivery_address,
                    delivery_lat, delivery_lng, live_location_active, location_updated_at
             FROM orders WHERE order_code = :code AND customer_phone_norm = :phone LIMIT 1'
        );
        $stmt->execute([':code' => $orderCode, ':phone' => $phoneNorm]);
    } else {
        json_response(['ok' => false, 'message' => 'Parameter pencarian lokasi tidak lengkap.'], 400);
    }

    $row = $stmt->fetch();
    if (!$row) {
        json_response(['ok' => false, 'message' => 'Pesanan tidak ditemukan.'], 404);
    }

    json_response(format_location_response($row));
} catch (Throwable $e) {
    json_response(['ok' => false, 'message' => 'Gagal memproses data lokasi.'], 500);
}
