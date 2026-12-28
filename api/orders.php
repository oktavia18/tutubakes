<?php
/**
 * POST /tutubakes/api/orders.php
 * Membuat pesanan baru dengan transaksi MySQL, pengecekan stok FOR UPDATE,
 * dan perhitungan ulang harga murni di sisi server.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$rl = rate_limit_hit('orders_create', rate_limit_client_ip(), 10, 600);
if (!$rl['allowed']) {
    header('Retry-After: ' . $rl['retry_after']);
    json_response([
        'ok'      => false,
        'message' => 'Terlalu banyak percobaan pemesanan. Silakan coba lagi dalam beberapa menit.',
    ], 429);
}

$input = get_json_input();
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$customerName    = trim((string) ($input['customer_name'] ?? ''));
$customerPhone   = trim((string) ($input['customer_phone'] ?? ''));
$fulfillmentType = trim((string) ($input['fulfillment_type'] ?? 'pickup'));
$paymentMethod   = trim((string) ($input['payment_method'] ?? 'transfer'));
$ewalletProvider = trim((string) ($input['ewallet_provider'] ?? ''));
$bankProvider    = trim((string) ($input['bank_provider'] ?? ''));
$deliveryAddress = trim((string) ($input['delivery_address'] ?? ''));
$pickupDatetime  = trim((string) ($input['pickup_datetime'] ?? ''));
$notes           = trim((string) ($input['notes'] ?? ''));
$rawLat          = $input['delivery_lat'] ?? null;
$rawLng          = $input['delivery_lng'] ?? null;
$liveLocActive   = !empty($input['live_location_active']) ? 1 : 0;
$deliveryLat     = null;
$deliveryLng     = null;
if ($rawLat !== null && $rawLng !== null && $rawLat !== '' && $rawLng !== '' && is_numeric($rawLat) && is_numeric($rawLng)) {
    $latVal = (float) $rawLat;
    $lngVal = (float) $rawLng;
    if ($latVal >= -90 && $latVal <= 90 && $lngVal >= -180 && $lngVal <= 180) {
        $deliveryLat = round($latVal, 7);
        $deliveryLng = round($lngVal, 7);
    }
}
$rawItems        = $input['items'] ?? [];

$phoneNorm = normalize_wa_phone($customerPhone);

// Validasi dasar
if (mb_strlen($customerName) < 2 || mb_strlen($customerName) > 100) {
    json_response(['ok' => false, 'message' => 'Nama pemesan wajib diisi (minimal 2 karakter).'], 422);
}

if (!is_valid_wa_phone($phoneNorm)) {
    json_response(['ok' => false, 'message' => 'Nomor WhatsApp tidak valid. Gunakan format seperti 081234567890.'], 422);
}

if (!in_array($fulfillmentType, ['pickup', 'delivery'], true)) {
    $fulfillmentType = 'pickup';
}

if (!isset(PAYMENT_METHODS[$paymentMethod])) {
    $paymentMethod = 'transfer';
}
if ($paymentMethod === 'ewallet') {
    if (!isset(EWALLET_PROVIDERS[$ewalletProvider])) {
        $ewalletProvider = 'qris';
    }
    $bankProvider = '';
} elseif ($paymentMethod === 'transfer') {
    if (!isset(BANK_PROVIDERS[$bankProvider])) {
        $bankProvider = 'bca';
    }
    $ewalletProvider = '';
} else {
    $ewalletProvider = '';
    $bankProvider = '';
}
$payInfo = payment_meta($paymentMethod);
$payDisplayLabel = format_payment_label($paymentMethod, $ewalletProvider ?: null, $bankProvider ?: null);
$ewInfo = ewallet_meta($ewalletProvider ?: null);
$bkInfo = bank_meta($bankProvider ?: null);

if ($fulfillmentType === 'delivery' && mb_strlen($deliveryAddress) < 8) {
    json_response(['ok' => false, 'message' => 'Alamat pengiriman lengkap wajib diisi untuk metode pengantaran.'], 422);
}

if (!is_array($rawItems) || count($rawItems) === 0) {
    json_response(['ok' => false, 'message' => 'Keranjang pesanan masih kosong.'], 422);
}

// Gabungkan item duplikat berdasarkan product_id
$requestedQty = [];
foreach ($rawItems as $item) {
    if (!is_array($item)) {
        continue;
    }
    $pid = (int) ($item['product_id'] ?? $item['id'] ?? 0);
    $qty = (int) ($item['quantity'] ?? $item['qty'] ?? 0);
    if ($pid <= 0 || $qty <= 0) {
        continue;
    }
    if ($qty > 99) {
        json_response(['ok' => false, 'message' => 'Jumlah maksimal per menu adalah 99.'], 422);
    }
    $requestedQty[$pid] = ($requestedQty[$pid] ?? 0) + $qty;
}

if (count($requestedQty) === 0) {
    json_response(['ok' => false, 'message' => 'Tidak ada item pesanan yang valid.'], 422);
}

$pdo = null;
try {
    $pdo = get_db();
    $pdo->beginTransaction();

    $productStmt = $pdo->prepare(
        'SELECT id, name, price, stock, is_active
         FROM products
         WHERE id = :id
         FOR UPDATE'
    );

    $verifiedItems = [];
    $subtotal = 0;

    foreach ($requestedQty as $pid => $qty) {
        $productStmt->execute([':id' => $pid]);
        $product = $productStmt->fetch();

        if (!$product || (int) $product['is_active'] !== 1) {
            $pdo->rollBack();
            json_response(['ok' => false, 'message' => 'Salah satu menu yang dipilih sudah tidak tersedia.'], 409);
        }

        $availableStock = (int) $product['stock'];
        if ($availableStock < $qty) {
            $pdo->rollBack();
            json_response([
                'ok' => false,
                'message' => sprintf(
                    'Stok "%s" tidak mencukupi (tersisa %d). Silakan sesuaikan jumlah pesanan.',
                    $product['name'],
                    $availableStock
                ),
            ], 409);
        }

        // Hitung harga murni dari database server
        $unitPrice = (int) $product['price'];
        $lineTotal = $unitPrice * $qty;
        $subtotal += $lineTotal;

        $verifiedItems[] = [
            'product_id'   => (int) $product['id'],
            'product_name' => (string) $product['name'],
            'unit_price'   => $unitPrice,
            'quantity'     => $qty,
            'line_total'   => $lineTotal,
        ];
    }

    $deliveryFee = ($fulfillmentType === 'delivery') ? DELIVERY_FEE : 0;
    // Kode unik 3 digit khusus transfer bank & e-wallet agar nominal mudah dicocokkan admin
    $uniqueCode = in_array($paymentMethod, ['transfer', 'ewallet'], true) ? random_int(101, 499) : 0;
    $totalAmount = $subtotal + $deliveryFee + $uniqueCode;
    $totalQtyCount = array_sum(array_column($verifiedItems, 'quantity'));

    // Pastikan kode pesanan unik
    $orderCode = generate_order_code();
    $checkCode = $pdo->prepare('SELECT id FROM orders WHERE order_code = :code LIMIT 1');
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $checkCode->execute([':code' => $orderCode]);
        if (!$checkCode->fetch()) {
            break;
        }
        $orderCode = generate_order_code();
    }

    // Susun pesan WhatsApp terstruktur
    $fulfillmentLabel = $fulfillmentType === 'delivery' ? 'Antar ke Alamat (Delivery)' : 'Ambil Sendiri (Pickup)';
    $waLines = [
        'Halo *' . APP_NAME . '*! Saya ingin mengonfirmasi pesanan:',
        '',
        '*Kode Pesanan:* ' . $orderCode,
        '*Nama:* ' . $customerName,
        '*No. WA:* ' . $customerPhone,
        '*Metode:* ' . $fulfillmentLabel,
        '*Pembayaran:* ' . $payDisplayLabel,
    ];
    if ($pickupDatetime !== '') {
        $waLines[] = '*Jadwal:* ' . $pickupDatetime;
    }
    if ($fulfillmentType === 'delivery' && $deliveryAddress !== '') {
        $waLines[] = '*Alamat:* ' . $deliveryAddress;
    }
    $waLines[] = '';
    $waLines[] = '*Detail Menu:*';
    foreach ($verifiedItems as $it) {
        $waLines[] = sprintf(
            '- %s x%d = %s',
            $it['product_name'],
            $it['quantity'],
            format_rupiah($it['line_total'])
        );
    }
    $waLines[] = '';
    $waLines[] = 'Subtotal: ' . format_rupiah($subtotal);
    if ($deliveryFee > 0) {
        $waLines[] = 'Ongkir estimasi: ' . format_rupiah($deliveryFee);
    }
    if ($uniqueCode > 0) {
        $waLines[] = 'Kode unik: ' . format_rupiah($uniqueCode);
    }
    $waLines[] = '*Total: ' . format_rupiah($totalAmount) . '*';
    if ($notes !== '') {
        $waLines[] = '';
        $waLines[] = '*Catatan:* ' . $notes;
    }
    $waLines[] = '';
    $waLines[] = 'Terima kasih!';
    $waMessage = implode("\n", $waLines);

    // Simpan header pesanan
    $hasCoords = ($fulfillmentType === 'delivery' && $deliveryLat !== null && $deliveryLng !== null);
    $insertOrder = $pdo->prepare(
        'INSERT INTO orders (
            order_code, customer_name, customer_phone, customer_phone_norm,
            fulfillment_type, payment_method, ewallet_provider, bank_provider, payment_status,
            delivery_address, delivery_lat, delivery_lng, live_location_active, location_updated_at,
            pickup_datetime, notes, subtotal, delivery_fee, unique_code, total_amount, status, wa_message
         ) VALUES (
            :order_code, :customer_name, :customer_phone, :customer_phone_norm,
            :fulfillment_type, :payment_method, :ewallet_provider, :bank_provider, :payment_status,
            :delivery_address, :delivery_lat, :delivery_lng, :live_location_active, :location_updated_at,
            :pickup_datetime, :notes, :subtotal, :delivery_fee, :unique_code, :total_amount, :status, :wa_message
         )'
    );
    $insertOrder->execute([
        ':order_code'           => $orderCode,
        ':customer_name'        => $customerName,
        ':customer_phone'       => $customerPhone,
        ':customer_phone_norm'  => $phoneNorm,
        ':fulfillment_type'     => $fulfillmentType,
        ':payment_method'       => $paymentMethod,
        ':ewallet_provider'     => $ewalletProvider !== '' ? $ewalletProvider : null,
        ':bank_provider'        => $bankProvider !== '' ? $bankProvider : null,
        ':payment_status'       => 'unpaid',
        ':delivery_address'     => $fulfillmentType === 'delivery' ? $deliveryAddress : null,
        ':delivery_lat'         => $hasCoords ? $deliveryLat : null,
        ':delivery_lng'         => $hasCoords ? $deliveryLng : null,
        ':live_location_active' => $hasCoords ? $liveLocActive : 0,
        ':location_updated_at'  => $hasCoords ? date('Y-m-d H:i:s') : null,
        ':pickup_datetime'      => $pickupDatetime !== '' ? mb_substr($pickupDatetime, 0, 100) : null,
        ':notes'                => $notes !== '' ? mb_substr($notes, 0, 1000) : null,
        ':subtotal'             => $subtotal,
        ':delivery_fee'         => $deliveryFee,
        ':unique_code'          => $uniqueCode,
        ':total_amount'         => $totalAmount,
        ':status'               => 'pending',
        ':wa_message'           => $waMessage,
    ]);
    $orderId = (int) $pdo->lastInsertId();

    // Simpan item pesanan & kurangi stok
    $insertItem = $pdo->prepare(
        'INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total)
         VALUES (:order_id, :product_id, :product_name, :unit_price, :quantity, :line_total)'
    );
    $updateStock = $pdo->prepare(
        'UPDATE products SET stock = stock - :qty WHERE id = :id AND stock >= :qty_check'
    );

    foreach ($verifiedItems as $it) {
        $insertItem->execute([
            ':order_id'     => $orderId,
            ':product_id'   => $it['product_id'],
            ':product_name' => $it['product_name'],
            ':unit_price'   => $it['unit_price'],
            ':quantity'     => $it['quantity'],
            ':line_total'   => $it['line_total'],
        ]);
        $updateStock->execute([
            ':qty'       => $it['quantity'],
            ':id'        => $it['product_id'],
            ':qty_check' => $it['quantity'],
        ]);
        if ($updateStock->rowCount() !== 1) {
            $pdo->rollBack();
            json_response([
                'ok'      => false,
                'message' => 'Stok berubah saat memproses pesanan. Silakan coba lagi.',
            ], 409);
        }
    }

    // Buat notifikasi otomatis untuk admin dashboard
    create_admin_notification(
        $pdo,
        $orderId,
        'new_order',
        'Pesanan Baru #' . $orderCode,
        sprintf(
            '%s memesan %d item · Total %s (%s)',
            $customerName,
            $totalQtyCount,
            format_rupiah($totalAmount),
            $payDisplayLabel
        )
    );

    $pdo->commit();

    $waUrl = build_whatsapp_url($waMessage);
    $paymentUrl = base_url('pembayaran.php?code=' . urlencode($orderCode) . '&phone=' . urlencode($phoneNorm));

    json_response([
        'ok'      => true,
        'message' => 'Pesanan berhasil dibuat!',
        'order'   => [
            'id'                   => $orderId,
            'order_code'           => $orderCode,
            'customer_name'        => $customerName,
            'customer_phone'       => $customerPhone,
            'customer_phone_norm'  => $phoneNorm,
            'fulfillment_type'     => $fulfillmentType,
            'fulfillment_label'    => $fulfillmentLabel,
            'payment_method'       => $paymentMethod,
            'ewallet_provider'     => $ewalletProvider !== '' ? $ewalletProvider : null,
            'ewallet_label'        => $ewInfo['label'] ?? null,
            'bank_provider'        => $bankProvider !== '' ? $bankProvider : null,
            'bank_label'           => $bkInfo['label'] ?? null,
            'payment_label'        => $payDisplayLabel,
            'payment_desc'         => $ewInfo['desc'] ?? ($bkInfo['desc'] ?? $payInfo['desc']),
            'payment_status'       => 'unpaid',
            'payment_status_label' => payment_status_meta('unpaid')['label'],
            'payment_url'          => $paymentUrl,
            'delivery_address'     => $fulfillmentType === 'delivery' ? $deliveryAddress : null,
            'delivery_lat'         => $hasCoords ? $deliveryLat : null,
            'delivery_lng'         => $hasCoords ? $deliveryLng : null,
            'live_location_active' => $hasCoords ? ($liveLocActive === 1) : false,
            'maps_url'             => $hasCoords ? sprintf('https://www.google.com/maps?q=%.7f,%.7f', $deliveryLat, $deliveryLng) : null,
            'pickup_datetime'      => $pickupDatetime !== '' ? $pickupDatetime : null,
            'notes'                => $notes !== '' ? $notes : null,
            'subtotal'             => $subtotal,
            'delivery_fee'         => $deliveryFee,
            'unique_code'          => $uniqueCode,
            'formatted_unique'     => format_rupiah($uniqueCode),
            'total_amount'         => $totalAmount,
            'formatted_subtotal'   => format_rupiah($subtotal),
            'formatted_delivery'   => format_rupiah($deliveryFee),
            'formatted_total'      => format_rupiah($totalAmount),
            'status'               => 'pending',
            'status_label'         => status_meta('pending')['label'],
            'wa_message'           => $waMessage,
            'wa_url'               => $waUrl,
            'created_at'         => date('c'),
            'created_at_label'   => format_datetime_id(date('Y-m-d H:i:s')),
            'items'              => array_map(static function (array $it): array {
                return [
                    'product_id'      => $it['product_id'],
                    'product_name'    => $it['product_name'],
                    'unit_price'      => $it['unit_price'],
                    'formatted_unit'  => format_rupiah($it['unit_price']),
                    'quantity'        => $it['quantity'],
                    'line_total'      => $it['line_total'],
                    'formatted_total' => format_rupiah($it['line_total']),
                ];
            }, $verifiedItems),
        ],
    ], 201);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response([
        'ok'      => false,
        'message' => 'Terjadi kesalahan saat menyimpan pesanan. Silakan coba lagi.',
    ], 500);
}
