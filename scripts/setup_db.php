<?php
/**
 * Skrip CLI persiapan & verifikasi database Tutu Bakes berdasarkan konfigurasi .env.
 * TIDAK BOLEH diakses melalui browser/web.
 *
 * Penggunaan:
 *   php scripts/setup_db.php                 # Membuat DB (jika belum ada) + impor tabel & seed
 *   php scripts/setup_db.php --no-create-db  # Khusus shared hosting (DB sudah dibuat lewat panel)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Akses ditolak. Skrip ini hanya dapat dijalankan melalui CLI.\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/report_helper.php';

$noCreateDb = in_array('--no-create-db', $argv, true);
$schemaFile = dirname(__DIR__) . '/database/schema_hosting.sql';

if (!is_file($schemaFile) || !is_readable($schemaFile)) {
    fwrite(STDERR, "File skema tidak ditemukan: {$schemaFile}\n");
    exit(1);
}

$initCommandAttr = defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
    ? constant('Pdo\\Mysql::ATTR_INIT_COMMAND')
    : PDO::MYSQL_ATTR_INIT_COMMAND;

try {
    echo "=== Persiapan Database Tutu Bakes ===\n";
    echo "Host     : " . DB_HOST . ':' . DB_PORT . "\n";
    echo "Database : " . DB_NAME . "\n";
    echo "User     : " . DB_USER . "\n";
    echo "Env      : " . APP_ENV . " (BASE_URL=" . BASE_URL . ")\n\n";

    if (!$noCreateDb) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', DB_NAME)) {
            throw new RuntimeException('Nama database hanya boleh berisi huruf, angka, dan underscore.');
        }
        $serverDsn = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
        $serverPdo = new PDO($serverDsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            $initCommandAttr  => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]);
        $serverPdo->exec(
            sprintf(
                'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                DB_NAME
            )
        );
        echo "[OK] Database `" . DB_NAME . "` siap.\n";
    }

    $pdo = get_db();
    $sql = file_get_contents($schemaFile);
    if ($sql === false) {
        throw new RuntimeException('Gagal membaca file skema SQL.');
    }

    // Pisahkan pernyataan SQL berdasarkan titik koma di akhir baris
    $lines = preg_split('/\R/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $statements = array_filter(
        array_map('trim', explode(";\n", implode("\n", $cleanLines))),
        static fn(string $s): bool => $s !== ''
    );

    foreach ($statements as $stmtSql) {
        $pdo->exec($stmtSql);
    }
    echo "[OK] Skema tabel & seed data berhasil diterapkan.\n";

    // Verifikasi semua tabel wajib
    $expectedTables = ['admins', 'products', 'orders', 'order_items', 'admin_notifications'];
    $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    foreach ($expectedTables as $tbl) {
        if (!in_array($tbl, $existingTables, true)) {
            throw new RuntimeException("Tabel wajib tidak ditemukan: {$tbl}");
        }
    }
    echo "[OK] Verifikasi 5 tabel utama: " . implode(', ', $expectedTables) . "\n";

    $productsCount = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $adminsCount   = (int) $pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn();
    $ordersCount   = (int) $pdo->query('SELECT COUNT(*) FROM orders')->fetchColumn();

    // Uji query laporan terhadap mode SQL server (termasuk ONLY_FULL_GROUP_BY)
    foreach (['daily', 'weekly', 'monthly', 'all'] as $period) {
        build_sales_report($pdo, $period);
    }
    echo "[OK] Uji query laporan penjualan (daily/weekly/monthly/all) lulus.\n";

    echo "\nRingkasan isi database:\n";
    echo "- Produk : {$productsCount}\n";
    echo "- Admin  : {$adminsCount}\n";
    echo "- Pesanan: {$ordersCount}\n";

    if ($adminsCount === 0) {
        echo "\n[INFO] Belum ada akun admin. Buat akun admin melalui CLI:\n";
        echo "  php scripts/create_admin.php admin \"PasswordKuat123!\" \"Owner Tutu Bakes\"\n";
    }

    echo "\nPersiapan database selesai!\n";
} catch (Throwable $e) {
    fwrite(STDERR, "[ERROR] Gagal menyiapkan database: " . $e->getMessage() . "\n");
    exit(1);
}
