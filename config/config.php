<?php
/**
 * Konfigurasi utama aplikasi Tutu Bakes.
 * Sesuaikan nilai database & WhatsApp di sini jika diperlukan.
 */

declare(strict_types=1);

require_once __DIR__ . '/env.php';

date_default_timezone_set(env_value('APP_TIMEZONE', 'Asia/Jakarta') ?: 'Asia/Jakarta');

// Mode aplikasi & error handling (production menyembunyikan error PHP dari browser)
define('APP_ENV', strtolower(trim((string) env_value('APP_ENV', 'development'))));
define('APP_DEBUG', filter_var(env_value('APP_DEBUG', APP_ENV === 'production' ? 'false' : 'true'), FILTER_VALIDATE_BOOLEAN));

if (APP_ENV === 'production' || !APP_DEBUG) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

// URL subfolder tempat aplikasi berjalan (wajib diawali & diakhiri slash)
if (!defined('BASE_URL')) {
    $rawBaseUrl = trim((string) env_value('BASE_URL', '/tutubakes/'));
    if ($rawBaseUrl === '' || $rawBaseUrl === '/') {
        define('BASE_URL', '/');
    } else {
        define('BASE_URL', '/' . trim($rawBaseUrl, '/') . '/');
    }
}

// Identitas Brand
define('APP_NAME', env_value('APP_NAME', 'Tutu Bakes') ?: 'Tutu Bakes');
define('APP_TAGLINE', 'Goodness You Can Taste');
define('APP_SUBTITLE', 'Home Made Bakery');
define('APP_LOCATION', 'Dapur Rumahan · Pesanan Fresh Made-by-Order');
define('APP_HOURS', 'Selasa – Minggu, 09.00 – 19.00 WIB');
define('APP_CLOSED_DAY', 'Senin (Hari Istirahat & Persiapan Bahan)');
define('APP_EMAIL', env_value('APP_EMAIL', 'halo@tutubakes.local') ?: 'halo@tutubakes.local');
define('APP_INSTAGRAM', env_value('APP_INSTAGRAM', '@taaryzka') ?: '@taaryzka');
define('APP_INSTAGRAM_URL', env_value('APP_INSTAGRAM_URL', 'https://www.instagram.com/taaryzka/') ?: 'https://www.instagram.com/taaryzka/');

// WhatsApp Pemesanan (format internasional tanpa tanda + atau spasi)
define('WHATSAPP_NUMBER', env_value('WHATSAPP_NUMBER', '6285157559061') ?: '6285157559061');
define('WHATSAPP_DISPLAY', env_value('WHATSAPP_DISPLAY', '0851-5755-9061') ?: '0851-5755-9061');

// Biaya pengiriman flat untuk opsi delivery (dalam Rupiah)
define('DELIVERY_FEE', (int) (env_value('DELIVERY_FEE', '12000') ?: 12000));

// Rekening Bank Tujuan Transfer M-Banking (ganti di .env sesuai rekening asli Tutu Bakes)
define('BANK_NAME', env_value('BANK_NAME', 'Bank BCA') ?: 'Bank BCA');
define('BANK_ACCOUNT_NUMBER', env_value('BANK_ACCOUNT_NUMBER', '1234567890') ?: '1234567890');
define('BANK_ACCOUNT_NAME', env_value('BANK_ACCOUNT_NAME', 'Tutu Bakes') ?: 'Tutu Bakes');

// Daftar pilihan bank untuk Transfer Bank (tampil di checkout form-pesanan.php)
// Nomor rekening dapat diatur per bank melalui .env (BANK_<KODE>_ACCOUNT & BANK_<KODE>_HOLDER)
define('BANK_PROVIDERS', [
    'seabank' => [
        'label'   => 'SeaBank',
        'desc'    => 'Transfer instan via SeaBank',
        'bg'      => '#F16522',
        'fg'      => '#FFFFFF',
        'badge'   => 'S',
        'account' => env_value('BANK_SEABANK_ACCOUNT', '901234567890') ?: '901234567890',
        'holder'  => env_value('BANK_SEABANK_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'bca' => [
        'label'   => 'Bank BCA',
        'desc'    => 'Transfer via myBCA / BCA mobile',
        'bg'      => '#0060AF',
        'fg'      => '#FFFFFF',
        'badge'   => 'BCA',
        'account' => env_value('BANK_BCA_ACCOUNT', BANK_ACCOUNT_NUMBER) ?: BANK_ACCOUNT_NUMBER,
        'holder'  => env_value('BANK_BCA_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'mandiri' => [
        'label'   => 'Bank Mandiri',
        'desc'    => "Transfer via Livin' by Mandiri",
        'bg'      => '#003D79',
        'fg'      => '#F9C42D',
        'badge'   => 'MDR',
        'account' => env_value('BANK_MANDIRI_ACCOUNT', '1230098765432') ?: '1230098765432',
        'holder'  => env_value('BANK_MANDIRI_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'bni' => [
        'label'   => 'Bank BNI',
        'desc'    => 'Transfer via BNI Mobile / wondr',
        'bg'      => '#F15A24',
        'fg'      => '#FFFFFF',
        'badge'   => 'BNI',
        'account' => env_value('BANK_BNI_ACCOUNT', '0987654321') ?: '0987654321',
        'holder'  => env_value('BANK_BNI_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'bri' => [
        'label'   => 'Bank BRI',
        'desc'    => 'Transfer via BRImo',
        'bg'      => '#00529C',
        'fg'      => '#FFFFFF',
        'badge'   => 'BRI',
        'account' => env_value('BANK_BRI_ACCOUNT', '123401001234500') ?: '123401001234500',
        'holder'  => env_value('BANK_BRI_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'bsi' => [
        'label'   => 'Bank Syariah Indonesia (BSI)',
        'desc'    => 'Transfer via BSI Mobile / BYOND',
        'bg'      => '#00A39D',
        'fg'      => '#FFFFFF',
        'badge'   => 'BSI',
        'account' => env_value('BANK_BSI_ACCOUNT', '7123456789') ?: '7123456789',
        'holder'  => env_value('BANK_BSI_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'permata' => [
        'label'   => 'Bank Permata',
        'desc'    => 'Transfer via PermataME',
        'bg'      => '#0072BC',
        'fg'      => '#FFFFFF',
        'badge'   => 'PM',
        'account' => env_value('BANK_PERMATA_ACCOUNT', '4123456789') ?: '4123456789',
        'holder'  => env_value('BANK_PERMATA_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'cimb' => [
        'label'   => 'Bank CIMB Niaga',
        'desc'    => 'Transfer via OCTO Mobile',
        'bg'      => '#78001A',
        'fg'      => '#FFFFFF',
        'badge'   => 'CN',
        'account' => env_value('BANK_CIMB_ACCOUNT', '701234567800') ?: '701234567800',
        'holder'  => env_value('BANK_CIMB_HOLDER', BANK_ACCOUNT_NAME) ?: BANK_ACCOUNT_NAME,
    ],
    'lainnya' => [
        'label'   => 'Bank lainnya',
        'desc'    => 'Menerima transfer dari semua bank.',
        'bg'      => '#1976D2',
        'fg'      => '#FFFFFF',
        'badge'   => 'BANK',
        'account' => BANK_ACCOUNT_NUMBER,
        'holder'  => BANK_ACCOUNT_NAME . ' (' . BANK_NAME . ')',
    ],
]);

// Konfigurasi Database MySQL / MariaDB (dibaca dari .env / environment server)
define('DB_HOST', env_value('TB_DB_HOST') ?? env_value('DB_HOST', '127.0.0.1'));
define('DB_PORT', env_value('TB_DB_PORT') ?? env_value('DB_PORT', '3306'));
define('DB_NAME', env_value('TB_DB_NAME') ?? env_value('DB_NAME', 'tutubakes_db'));
define('DB_USER', env_value('TB_DB_USER') ?? env_value('DB_USER', 'root'));
define('DB_PASS', env_value('TB_DB_PASS') ?? env_value('DB_PASS', ''));
define('DB_CHARSET', 'utf8mb4');

// Pengaturan sesi PHP
define('SESSION_NAME', 'tutubakes_session');
define('ADMIN_SESSION_KEY', 'tutubakes_admin');

// Daftar kategori produk resmi
const PRODUCT_CATEGORIES = [
    'brownies'    => 'Brownies',
    'cookies'     => 'Cookies',
    'cake'        => 'Cake',
    'dessert-box' => 'Dessert Box',
];

// Daftar metode pembayaran resmi (tampil di checkout form-pesanan.php)
const PAYMENT_METHODS = [
    'cash'     => ['label' => 'Tunai',         'desc' => 'Bayar saat terima',           'note' => 'Siapkan uang tunai saat mengambil pesanan atau ketika pesanan tiba.'],
    'transfer' => ['label' => 'Transfer bank', 'desc' => 'Transfer m-Banking & upload', 'note' => 'Setelah membuat pesanan, Anda langsung diarahkan ke halaman transfer bank & upload bukti bayar.'],
    'ewallet'  => ['label' => 'E-Wallet',      'desc' => 'QRIS, GoPay, OVO, DANA, dll', 'note' => 'Pilih aplikasi e-wallet favorit Anda di bawah, lalu lanjut ke halaman pembayaran & upload bukti.'],
];

// Daftar provider E-Wallet (nomor tujuan dapat diatur via .env: EWALLET_<KODE>_ACCOUNT)
$defaultEwalletPhone = env_value('EWALLET_DEFAULT_PHONE', '085157559061') ?: '085157559061';
define('EWALLET_PROVIDERS', [
    'qris' => [
        'label'   => 'QRIS',
        'desc'    => 'Simpan QR dan bayar',
        'bg'      => '#F4F1EA',
        'fg'      => '#2A150B',
        'badge'   => 'QR',
        'account' => env_value('EWALLET_QRIS_ACCOUNT', 'NMID: ID1020304050607 (Tutu Bakes)') ?: 'NMID: ID1020304050607 (Tutu Bakes)',
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'blu' => [
        'label'   => 'blu by BCA Digital',
        'desc'    => 'Bayar di aplikasi blu',
        'bg'      => '#1BC4C9',
        'fg'      => '#FFFFFF',
        'badge'   => 'blu',
        'account' => env_value('EWALLET_BLU_ACCOUNT', '001234567890') ?: '001234567890',
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'gopay' => [
        'label'   => 'GoPay',
        'desc'    => 'Bayar di aplikasi Gojek',
        'bg'      => '#00AED6',
        'fg'      => '#FFFFFF',
        'badge'   => 'GP',
        'account' => env_value('EWALLET_GOPAY_ACCOUNT', $defaultEwalletPhone) ?: $defaultEwalletPhone,
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'shopeepay' => [
        'label'   => 'ShopeePay',
        'desc'    => 'Bayar dengan ShopeePay',
        'bg'      => '#EE4D2D',
        'fg'      => '#FFFFFF',
        'badge'   => 'SP',
        'account' => env_value('EWALLET_SHOPEEPAY_ACCOUNT', $defaultEwalletPhone) ?: $defaultEwalletPhone,
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'ovo' => [
        'label'   => 'OVO',
        'desc'    => 'Bayar di aplikasi OVO',
        'bg'      => '#4C3494',
        'fg'      => '#FFFFFF',
        'badge'   => 'OVO',
        'account' => env_value('EWALLET_OVO_ACCOUNT', $defaultEwalletPhone) ?: $defaultEwalletPhone,
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'dana' => [
        'label'   => 'DANA',
        'desc'    => 'Bayar di aplikasi DANA',
        'bg'      => '#118EEA',
        'fg'      => '#FFFFFF',
        'badge'   => 'DN',
        'account' => env_value('EWALLET_DANA_ACCOUNT', $defaultEwalletPhone) ?: $defaultEwalletPhone,
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'jenius' => [
        'label'   => 'Jenius Pay',
        'desc'    => 'Bayar di aplikasi Jenius',
        'bg'      => '#00A3E0',
        'fg'      => '#FFFFFF',
        'badge'   => 'JP',
        'account' => env_value('EWALLET_JENIUS_ACCOUNT', '$tutubakes') ?: '$tutubakes',
        'holder'  => BANK_ACCOUNT_NAME,
    ],
    'gopaylater' => [
        'label'   => 'GoPayLater',
        'desc'    => 'Bayar di aplikasi Gojek',
        'bg'      => '#48B3E3',
        'fg'      => '#FFFFFF',
        'badge'   => 'GL',
        'account' => env_value('EWALLET_GOPAYLATER_ACCOUNT', $defaultEwalletPhone) ?: $defaultEwalletPhone,
        'holder'  => BANK_ACCOUNT_NAME,
    ],
]);

// Status verifikasi pembayaran
const PAYMENT_STATUSES = [
    'unpaid'               => ['label' => 'Belum Bayar',         'badge' => 'status-pending'],
    'pending_verification' => ['label' => 'Menunggu Verifikasi', 'badge' => 'status-baking'],
    'verified'             => ['label' => 'Terverifikasi',       'badge' => 'status-completed'],
    'rejected'             => ['label' => 'Ditolak',             'badge' => 'status-cancelled'],
];

// Daftar status pesanan & label bahasa Indonesia
const ORDER_STATUSES = [
    'pending'   => ['label' => 'Menunggu Konfirmasi', 'badge' => 'status-pending',   'desc' => 'Pesanan masuk dan menunggu konfirmasi melalui WhatsApp.'],
    'confirmed' => ['label' => 'Dikonfirmasi',        'badge' => 'status-confirmed', 'desc' => 'Pesanan telah dikonfirmasi dan masuk antrean produksi.'],
    'baking'    => ['label' => 'Sedang Dipanggang',   'badge' => 'status-baking',    'desc' => 'Adonan sedang dipanggang fresh di dapur Tutu Bakes.'],
    'ready'     => ['label' => 'Siap Diambil / Kirim','badge' => 'status-ready',     'desc' => 'Pesanan sudah dikemas rapi dan siap diambil atau diantar.'],
    'completed' => ['label' => 'Selesai',             'badge' => 'status-completed', 'desc' => 'Pesanan telah diterima pelanggan. Terima kasih!'],
    'cancelled' => ['label' => 'Dibatalkan',          'badge' => 'status-cancelled', 'desc' => 'Pesanan dibatalkan. Hubungi kami jika ada pertanyaan.'],
];

// Inisialisasi sesi aman (mendukung deteksi HTTPS langsung maupun di belakang proxy/Cloudflare)
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $isHttps,
    ]);
    session_start();
}
