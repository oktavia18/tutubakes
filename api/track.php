<?php
/**
 * POST /tutubakes/api/track.php
 * Melacak pesanan berdasarkan nomor WhatsApp (order_code opsional).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$rl = rate_limit_hit('track_orders', rate_limit_client_ip(), 25, 300);
if (!$rl['allowed']) {
    header('Retry-After: ' . $rl['retry_after']);
    json_response([
        'ok'      => false,
        'message' => 'Terlalu banyak permintaan pelacakan. Silakan coba lagi dalam beberapa menit.',
    ], 429);
}

$input = get_json_input();
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$phone     = trim((string) ($input['phone'] ?? $input['customer_phone'] ?? ''));
$orderCode = strtoupper(trim((string) ($input['order_code'] ?? '')));
$phoneNorm = normalize_wa_phone($phone);

if ($phoneNorm === '' || !is_valid_wa_phone($phoneNorm)) {
    json_response([
        'ok'      => false,
        'message' => 'Masukkan nomor WhatsApp yang valid (contoh: 081234567890).',
    ], 422);
}

try {
    $pdo = get_db();

    if ($orderCode !== '') {
        $stmt = $pdo->prepare(
            'SELECT id, order_code, customer_name, customer_phone, customer_phone_norm, fulfillment_type,
                    payment_method, ewallet_provider, bank_provider, payment_status, payment_proof, sender_name,
                    payment_submitted_at, payment_verified_at,
                    delivery_address, delivery_lat, delivery_lng, live_location_active, location_updated_at,
                    pickup_datetime, notes,
                    subtotal, delivery_fee, unique_code, total_amount, status, wa_message,
                    created_at, updated_at
             FROM orders
             WHERE customer_phone_norm = :phone AND order_code = :code
             ORDER BY created_at DESC, id DESC
             LIMIT 10'
        );
        $stmt->execute([
            ':phone' => $phoneNorm,
            ':code'  => $orderCode,
        ]);
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, order_code, customer_name, customer_phone, customer_phone_norm, fulfillment_type,
                    payment_method, ewallet_provider, bank_provider, payment_status, payment_proof, sender_name,
                    payment_submitted_at, payment_verified_at,
                    delivery_address, delivery_lat, delivery_lng, live_location_active, location_updated_at,
                    pickup_datetime, notes,
                    subtotal, delivery_fee, unique_code, total_amount, status, wa_message,
                    created_at, updated_at
             FROM orders
             WHERE customer_phone_norm = :phone
             ORDER BY created_at DESC, id DESC
             LIMIT 10'
        );
        $stmt->execute([
            ':phone' => $phoneNorm,
        ]);
    }

    $orderRows = $stmt->fetchAll();

    if (count($orderRows) === 0) {
        json_response([
            'ok'      => false,
            'message' => 'Belum ditemukan pesanan dengan nomor WhatsApp tersebut. Pastikan nomor sudah sama dengan saat checkout.',
        ], 404);
    }

    $itemsStmt = $pdo->prepare(
        'SELECT product_id, product_name, unit_price, quantity, line_total
         FROM order_items
         WHERE order_id = :order_id
         ORDER BY id ASC'
    );

    $isVerifiedWithCode = ($orderCode !== '');

    $ordersFormatted = [];
    foreach ($orderRows as $order) {
        $itemsStmt->execute([':order_id' => (int) $order['id']]);
        $items = $itemsStmt->fetchAll();

        $meta = status_meta((string) $order['status']);
        $payMethod = (string) ($order['payment_method'] ?? 'transfer');
        $ewProvider = $order['ewallet_provider'] !== null ? (string) $order['ewallet_provider'] : null;
        $bkProvider = $order['bank_provider'] !== null ? (string) $order['bank_provider'] : null;
        $payMeta = payment_meta($payMethod);
        $ewMeta = ewallet_meta($ewProvider);
        $bkMeta = bank_meta($bkProvider);
        $payStatusKey = (string) ($order['payment_status'] ?? 'unpaid');
        $payStatusMeta = payment_status_meta($payStatusKey);

        $rawCode = (string) $order['order_code'];
        $displayCode = $isVerifiedWithCode
            ? $rawCode
            : (strlen($rawCode) > 4 ? substr($rawCode, 0, -4) . '****' : '****');

        $followUpMsg = 'Halo ' . APP_NAME . ', saya ingin menanyakan status pesanan dengan kode *' . ($isVerifiedWithCode ? $rawCode : 'pesanan saya') . '*.';
        $paymentUrl = $isVerifiedWithCode
            ? base_url('pembayaran.php?code=' . urlencode($rawCode) . '&phone=' . urlencode((string) $order['customer_phone_norm']))
            : null;

        $dLat = $isVerifiedWithCode && $order['delivery_lat'] !== null ? (float) $order['delivery_lat'] : null;
        $dLng = $isVerifiedWithCode && $order['delivery_lng'] !== null ? (float) $order['delivery_lng'] : null;
        $hasLoc = ($dLat !== null && $dLng !== null);
        $mapsUrl = $hasLoc ? sprintf('https://www.google.com/maps?q=%.7f,%.7f', $dLat, $dLng) : null;

        $ordersFormatted[] = [
            'order_code'             => $displayCode,
            'details_masked'         => !$isVerifiedWithCode,
            'customer_name'          => (string) $order['customer_name'],
            'customer_phone'         => (string) $order['customer_phone'],
            'fulfillment_type'       => (string) $order['fulfillment_type'],
            'fulfillment_label'      => $order['fulfillment_type'] === 'delivery' ? 'Antar ke Alamat (Delivery)' : 'Ambil Sendiri (Pickup)',
            'payment_method'         => $payMethod,
            'ewallet_provider'       => $ewProvider,
            'ewallet_label'          => $ewMeta['label'] ?? null,
            'bank_provider'          => $bkProvider,
            'bank_label'             => $bkMeta['label'] ?? null,
            'payment_label'          => format_payment_label($payMethod, $ewProvider, $bkProvider),
            'payment_desc'           => $ewMeta['desc'] ?? ($bkMeta['desc'] ?? $payMeta['desc']),
            'payment_status'         => $payStatusKey,
            'payment_status_label'   => $payStatusMeta['label'],
            'payment_status_badge'   => $payStatusMeta['badge'],
            'payment_url'            => $paymentUrl,
            'sender_name'            => $isVerifiedWithCode ? $order['sender_name'] : null,
            'has_proof'              => !empty($order['payment_proof']),
            'delivery_address'       => $isVerifiedWithCode
                ? $order['delivery_address']
                : mask_sensitive_address($order['delivery_address'] !== null ? (string) $order['delivery_address'] : null),
            'delivery_lat'           => $dLat,
            'delivery_lng'           => $dLng,
            'has_location'           => $hasLoc,
            'live_location_active'   => $isVerifiedWithCode && (((int) ($order['live_location_active'] ?? 0)) === 1),
            'location_updated_label' => ($isVerifiedWithCode && !empty($order['location_updated_at'])) ? format_datetime_id((string) $order['location_updated_at']) : null,
            'maps_url'               => $mapsUrl,
            'pickup_datetime'      => $order['pickup_datetime'],
            'notes'                => $isVerifiedWithCode ? $order['notes'] : null,
            'subtotal'             => (int) $order['subtotal'],
            'delivery_fee'         => (int) $order['delivery_fee'],
            'unique_code'          => (int) ($order['unique_code'] ?? 0),
            'formatted_unique'     => format_rupiah((int) ($order['unique_code'] ?? 0)),
            'total_amount'         => (int) $order['total_amount'],
            'formatted_subtotal' => format_rupiah((int) $order['subtotal']),
            'formatted_delivery' => format_rupiah((int) $order['delivery_fee']),
            'formatted_total'    => format_rupiah((int) $order['total_amount']),
            'status'             => (string) $order['status'],
            'status_label'       => $meta['label'],
            'status_badge'       => $meta['badge'],
            'status_desc'        => $meta['desc'],
            'wa_url'             => build_whatsapp_url($isVerifiedWithCode ? ($order['wa_message'] ?: $followUpMsg) : $followUpMsg),
            'wa_followup_url'    => build_whatsapp_url($followUpMsg),
            'created_at'         => (string) $order['created_at'],
            'created_at_label'   => format_datetime_id((string) $order['created_at']),
            'updated_at_label'   => format_datetime_id((string) $order['updated_at']),
            'items'              => array_map(static function (array $it): array {
                return [
                    'product_id'      => $it['product_id'] !== null ? (int) $it['product_id'] : null,
                    'product_name'    => (string) $it['product_name'],
                    'unit_price'      => (int) $it['unit_price'],
                    'formatted_unit'  => format_rupiah((int) $it['unit_price']),
                    'quantity'        => (int) $it['quantity'],
                    'line_total'      => (int) $it['line_total'],
                    'formatted_total' => format_rupiah((int) $it['line_total']),
                ];
            }, $items),
        ];
    }

    json_response([
        'ok'     => true,
        'count'  => count($ordersFormatted),
        'order'  => $ordersFormatted[0],
        'orders' => $ordersFormatted,
    ]);
} catch (Throwable $e) {
    json_response([
        'ok'      => false,
        'message' => 'Gagal melacak pesanan saat ini.',
    ], 500);
}
