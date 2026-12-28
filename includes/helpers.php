<?php
/**
 * Kumpulan fungsi bantu global Tutu Bakes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

/**
 * Menghasilkan URL absolut relatif terhadap BASE_URL (/tutubakes/).
 */
function base_url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return BASE_URL . $clean;
}

/**
 * Escape string untuk mencegah XSS pada output HTML.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format angka menjadi Rupiah, contoh: Rp 65.000
 */
function format_rupiah(int|float $amount): string
{
    return 'Rp ' . number_format((float) $amount, 0, ',', '.');
}

/**
 * Normalisasi nomor telepon / WhatsApp Indonesia ke format 628xxxxxxxxx.
 */
function normalize_wa_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '62' . $digits;
    }
    return $digits;
}

/**
 * Validasi nomor WhatsApp yang sudah dinormalisasi.
 */
function is_valid_wa_phone(string $normalized): bool
{
    return (bool) preg_match('/^628\d{7,12}$/', $normalized);
}

/**
 * Membuat kode pesanan unik, contoh: TB-20261225-K7M4
 */
function generate_order_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $rand = '';
    for ($i = 0; $i < 4; $i++) {
        $rand .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return 'TB-' . date('Ymd') . '-' . $rand;
}

/**
 * Membangun tautan wa.me lengkap dengan pesan ter-encode.
 */
function build_whatsapp_url(string $message, ?string $phone = null): string
{
    $target = $phone ? normalize_wa_phone($phone) : WHATSAPP_NUMBER;
    return 'https://wa.me/' . $target . '?text=' . rawurlencode($message);
}

/**
 * Mengembalikan URL gambar produk aman di bawah BASE_URL.
 */
function product_image_url(?string $imagePath): string
{
    $path = trim((string) $imagePath);
    if ($path === '') {
        return base_url('assets/images/logo-tutu-bakes.png');
    }
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
        return $path;
    }
    return base_url($path);
}

/**
 * Metadata status pesanan (label, kelas badge, deskripsi).
 */
function status_meta(string $status): array
{
    return ORDER_STATUSES[$status] ?? [
        'label' => ucfirst($status),
        'badge' => 'status-pending',
        'desc'  => 'Status pesanan diperbarui.',
    ];
}

/**
 * Metadata metode pembayaran (label, deskripsi, catatan).
 */
function payment_meta(string $method): array
{
    if ($method === 'qris') {
        return ['label' => 'E-Wallet (QRIS)', 'desc' => 'Simpan QR dan bayar', 'note' => ''];
    }
    return PAYMENT_METHODS[$method] ?? PAYMENT_METHODS['transfer'];
}

/**
 * Metadata provider E-Wallet (label, desc, akun tujuan, warna ikon).
 */
function ewallet_meta(?string $provider): ?array
{
    if ($provider === null || $provider === '') {
        return null;
    }
    return EWALLET_PROVIDERS[$provider] ?? null;
}

/**
 * Metadata provider Bank Transfer (label, desc, rekening tujuan, warna ikon).
 */
function bank_meta(?string $provider): ?array
{
    if ($provider === null || $provider === '') {
        return null;
    }
    return BANK_PROVIDERS[$provider] ?? null;
}

/**
 * Label pembayaran lengkap, mis: "E-Wallet · GoPay" atau "Transfer bank · SeaBank".
 */
function format_payment_label(string $method, ?string $ewalletProvider = null, ?string $bankProvider = null): string
{
    $base = payment_meta($method)['label'];
    if ($method === 'ewallet') {
        $ew = ewallet_meta($ewalletProvider);
        if ($ew) {
            return $base . ' · ' . $ew['label'];
        }
    } elseif ($method === 'transfer') {
        $bk = bank_meta($bankProvider);
        if ($bk) {
            return $base . ' · ' . $bk['label'];
        }
    }
    return $base;
}

/**
 * Metadata status pembayaran (label & kelas badge).
 */
function payment_status_meta(string $status): array
{
    return PAYMENT_STATUSES[$status] ?? PAYMENT_STATUSES['unpaid'];
}

/**
 * Menyimpan notifikasi otomatis untuk admin dashboard.
 */
function create_admin_notification(PDO $pdo, ?int $orderId, string $type, string $title, string $message): int
{
    if (!in_array($type, ['new_order', 'payment_proof_uploaded'], true)) {
        return 0;
    }
    $stmt = $pdo->prepare(
        'INSERT INTO admin_notifications (order_id, type, title, message, is_read)
         VALUES (:order_id, :type, :title, :message, 0)'
    );
    $stmt->execute([
        ':order_id' => $orderId,
        ':type'     => $type,
        ':title'    => mb_substr($title, 0, 120),
        ':message'  => mb_substr($message, 0, 255),
    ]);
    return (int) $pdo->lastInsertId();
}

/**
 * Format tanggal Indonesia sederhana.
 */
function format_datetime_id(?string $datetime): string
{
    if (!$datetime) {
        return '-';
    }
    $ts = strtotime($datetime);
    if ($ts === false) {
        return e($datetime);
    }
    $months = [
        1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
        'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des',
    ];
    $m = $months[(int) date('n', $ts)] ?? date('M', $ts);
    return date('d', $ts) . ' ' . $m . ' ' . date('Y, H:i', $ts) . ' WIB';
}

/**
 * Mengirim respons JSON dan menghentikan eksekusi.
 */
function json_response(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Membaca body JSON request dengan aman.
 */
function get_json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Membuat slug aman untuk URL/file dari string.
 */
function slugify(string $text): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

/**
 * Membangun URL aman ke proxy bukti pembayaran (uploads/payments/ diblokir langsung).
 */
function payment_proof_admin_url(?string $proofPath, int $orderId): ?string
{
    if (empty($proofPath) || $orderId <= 0) {
        return null;
    }
    return base_url('api/payment_proof.php?order_id=' . $orderId);
}

/**
 * Membangun URL aman bukti pembayaran untuk pelanggan pemilik pesanan.
 */
function payment_proof_customer_url(?string $proofPath, string $orderCode, string $phoneNorm): ?string
{
    if (empty($proofPath) || $orderCode === '' || $phoneNorm === '') {
        return null;
    }
    return base_url(
        'api/payment_proof.php?code=' . urlencode($orderCode) . '&phone=' . urlencode($phoneNorm)
    );
}

/**
 * Masking sebagian teks sensitif (seperti alamat pengiriman) saat pelacakan tanpa kode pesanan.
 */
function mask_sensitive_address(?string $address): ?string
{
    $clean = trim((string) $address);
    if ($clean === '') {
        return null;
    }
    $len = mb_strlen($clean);
    if ($len <= 10) {
        return mb_substr($clean, 0, 2) . str_repeat('*', max(3, $len - 2));
    }
    return mb_substr($clean, 0, 8) . '…' . mb_substr($clean, -4) . ' (masukkan kode pesanan untuk detail)';
}

/**
 * Redirect aman ke path internal.
 */
function redirect_to(string $path): never
{
    header('Location: ' . base_url($path));
    exit;
}
