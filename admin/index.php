<?php
/**
 * Dashboard Admin Tutu Bakes:
 * - Tab Pesanan: pantau & ubah status pesanan
 * - Tab Produk: tambah menu baru, ubah harga/stok/status aktif, upload foto
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/report_helper.php';
require_once __DIR__ . '/../config/db.php';

require_admin();

$admin = admin_user();
$pdo = get_db();

$tab = (string) ($_GET['tab'] ?? 'orders');
if (!in_array($tab, ['orders', 'products', 'reports'], true)) {
    $tab = 'orders';
}
$reportPeriod = (string) ($_GET['period'] ?? 'daily');
if (!in_array($reportPeriod, ['daily', 'weekly', 'monthly', 'all'], true)) {
    $reportPeriod = 'daily';
}

$flashSuccess = null;
$flashError = null;

/**
 * Helper upload gambar produk opsional yang aman.
 */
function handle_product_image_upload(array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Gagal mengunggah gambar produk.');
    }
    if (($file['size'] ?? 0) > 3 * 1024 * 1024) {
        throw new RuntimeException('Ukuran gambar maksimal 3 MB.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string) $file['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Format gambar harus JPG, PNG, atau WEBP.');
    }

    $dir = dirname(__DIR__) . '/assets/images/products';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Folder penyimpanan gambar tidak dapat dibuat.');
    }

    $filename = 'menu-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $allowed[$mime];
    $dest = $dir . '/' . $filename;
    if (!move_uploaded_file((string) $file['tmp_name'], $dest)) {
        throw new RuntimeException('Gagal memindahkan file gambar.');
    }
    return 'assets/images/products/' . $filename;
}

/* ---------- Handle POST Actions ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'update_order_status') {
            $tab = 'orders';
            $orderId = (int) ($_POST['order_id'] ?? 0);
            $newStatus = (string) ($_POST['status'] ?? '');

            if ($orderId <= 0 || !isset(ORDER_STATUSES[$newStatus])) {
                throw new RuntimeException('Data status pesanan tidak valid.');
            }

            $pdo->beginTransaction();
            $curStmt = $pdo->prepare('SELECT id, order_code, status FROM orders WHERE id = :id FOR UPDATE');
            $curStmt->execute([':id' => $orderId]);
            $curOrder = $curStmt->fetch();

            if (!$curOrder) {
                $pdo->rollBack();
                throw new RuntimeException('Pesanan tidak ditemukan.');
            }

            $oldStatus = (string) $curOrder['status'];

            // Kembalikan stok jika pesanan baru dibatalkan
            if ($oldStatus !== 'cancelled' && $newStatus === 'cancelled') {
                $itemsStmt = $pdo->prepare('SELECT product_id, quantity FROM order_items WHERE order_id = :id');
                $itemsStmt->execute([':id' => $orderId]);
                $restore = $pdo->prepare('UPDATE products SET stock = stock + :qty WHERE id = :pid');
                foreach ($itemsStmt->fetchAll() as $it) {
                    if ($it['product_id'] !== null) {
                        $restore->execute([':qty' => (int) $it['quantity'], ':pid' => (int) $it['product_id']]);
                    }
                }
            } elseif ($oldStatus === 'cancelled' && $newStatus !== 'cancelled') {
                // Kurangi stok kembali bila pesanan yang dibatalkan diaktifkan ulang
                $itemsStmt = $pdo->prepare('SELECT product_id, product_name, quantity FROM order_items WHERE order_id = :id');
                $itemsStmt->execute([':id' => $orderId]);
                $lockProd = $pdo->prepare('SELECT id, name, stock FROM products WHERE id = :pid FOR UPDATE');
                $deduct = $pdo->prepare('UPDATE products SET stock = stock - :qty WHERE id = :pid AND stock >= :qty_check');
                foreach ($itemsStmt->fetchAll() as $it) {
                    if ($it['product_id'] === null) {
                        continue;
                    }
                    $pid = (int) $it['product_id'];
                    $qty = (int) $it['quantity'];
                    $lockProd->execute([':pid' => $pid]);
                    $prod = $lockProd->fetch();
                    if (!$prod) {
                        continue;
                    }
                    if ((int) $prod['stock'] < $qty) {
                        $pdo->rollBack();
                        throw new RuntimeException(sprintf(
                            'Gagal mengaktifkan kembali pesanan: stok "%s" tersisa %d (dibutuhkan %d).',
                            $prod['name'],
                            (int) $prod['stock'],
                            $qty
                        ));
                    }
                    $deduct->execute([':qty' => $qty, ':pid' => $pid, ':qty_check' => $qty]);
                }
            }

            $upd = $pdo->prepare('UPDATE orders SET status = :status WHERE id = :id');
            $upd->execute([':status' => $newStatus, ':id' => $orderId]);
            $pdo->commit();
            $flashSuccess = 'Status pesanan ' . $curOrder['order_code'] . ' diperbarui menjadi "' . status_meta($newStatus)['label'] . '".';
        } elseif ($action === 'verify_payment') {
            $tab = 'orders';
            $orderId = (int) ($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                throw new RuntimeException('Pesanan tidak valid.');
            }
            $pdo->beginTransaction();
            $stStmt = $pdo->prepare('SELECT id, order_code, status FROM orders WHERE id = :id FOR UPDATE');
            $stStmt->execute([':id' => $orderId]);
            $ordRow = $stStmt->fetch();
            if (!$ordRow) {
                $pdo->rollBack();
                throw new RuntimeException('Pesanan tidak ditemukan.');
            }
            $nextStatus = $ordRow['status'] === 'pending' ? 'confirmed' : (string) $ordRow['status'];
            $upd = $pdo->prepare(
                "UPDATE orders
                 SET payment_status = 'verified',
                     payment_verified_at = NOW(),
                     status = :status
                 WHERE id = :id"
            );
            $upd->execute([':status' => $nextStatus, ':id' => $orderId]);
            // Tandai notifikasi terkait pesanan ini sebagai dibaca
            $markStmt = $pdo->prepare('UPDATE admin_notifications SET is_read = 1 WHERE order_id = :id');
            $markStmt->execute([':id' => $orderId]);
            $pdo->commit();
            $flashSuccess = 'Pembayaran #' . $ordRow['order_code'] . ' berhasil diverifikasi (Terverifikasi)! Status pesanan: ' . status_meta($nextStatus)['label'] . '.';
        } elseif ($action === 'reject_payment') {
            $tab = 'orders';
            $orderId = (int) ($_POST['order_id'] ?? 0);
            if ($orderId <= 0) {
                throw new RuntimeException('Pesanan tidak valid.');
            }
            $stStmt = $pdo->prepare('SELECT id, order_code FROM orders WHERE id = :id LIMIT 1');
            $stStmt->execute([':id' => $orderId]);
            $ordRow = $stStmt->fetch();
            if (!$ordRow) {
                throw new RuntimeException('Pesanan tidak ditemukan.');
            }
            $upd = $pdo->prepare("UPDATE orders SET payment_status = 'rejected' WHERE id = :id");
            $upd->execute([':id' => $orderId]);
            $markStmt = $pdo->prepare('UPDATE admin_notifications SET is_read = 1 WHERE order_id = :id');
            $markStmt->execute([':id' => $orderId]);
            $flashSuccess = 'Bukti transfer #' . $ordRow['order_code'] . ' ditolak. Pelanggan dapat mengunggah ulang bukti baru.';
        } elseif ($action === 'add_product') {
            $tab = 'products';
            $name = trim((string) ($_POST['name'] ?? ''));
            $category = (string) ($_POST['category'] ?? 'brownies');
            $serving = trim((string) ($_POST['serving_info'] ?? ''));
            $flavor = trim((string) ($_POST['flavor_info'] ?? ''));
            $shelfLife = trim((string) ($_POST['shelf_life'] ?? ''));
            $desc = trim((string) ($_POST['description'] ?? ''));
            $price = max(0, (int) ($_POST['price'] ?? 0));
            $stock = max(0, (int) ($_POST['stock'] ?? 0));
            $badge = trim((string) ($_POST['badge'] ?? ''));

            if ($name === '' || $price <= 0) {
                throw new RuntimeException('Nama produk dan harga (> 0) wajib diisi.');
            }
            if (!isset(PRODUCT_CATEGORIES[$category])) {
                $category = 'brownies';
            }

            $slug = slugify($name) ?: ('menu-' . time());
            $checkSlug = $pdo->prepare('SELECT id FROM products WHERE slug = :slug LIMIT 1');
            $checkSlug->execute([':slug' => $slug]);
            if ($checkSlug->fetch()) {
                $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            }

            $uploadedPath = null;
            if (isset($_FILES['image']) && is_array($_FILES['image'])) {
                $uploadedPath = handle_product_image_upload($_FILES['image']);
            }
            $imagePath = $uploadedPath ?? 'assets/images/logo-tutu-bakes.png';

            $ins = $pdo->prepare(
                'INSERT INTO products (slug, name, category, category_label, description, serving_info, flavor_info, shelf_life, price, stock, badge, image_path, is_active, sort_order)
                 VALUES (:slug, :name, :cat, :cat_label, :desc, :serving, :flavor, :shelf, :price, :stock, :badge, :img, 1, 99)'
            );
            $ins->execute([
                ':slug'      => $slug,
                ':name'      => $name,
                ':cat'       => $category,
                ':cat_label' => PRODUCT_CATEGORIES[$category],
                ':desc'      => $desc !== '' ? $desc : 'Produk homemade fresh dari dapur Tutu Bakes.',
                ':serving'   => $serving,
                ':flavor'    => $flavor,
                ':shelf'     => $shelfLife,
                ':price'     => $price,
                ':stock'     => $stock,
                ':badge'     => $badge !== '' ? $badge : null,
                ':img'       => $imagePath,
            ]);
            $flashSuccess = 'Menu baru "' . $name . '" berhasil ditambahkan.';
        } elseif ($action === 'adjust_stock') {
            $tab = 'products';
            $pid = (int) ($_POST['product_id'] ?? 0);
            $mode = (string) ($_POST['mode'] ?? '');
            if ($pid <= 0) {
                throw new RuntimeException('Produk tidak valid.');
            }
            if ($mode === 'zero') {
                $upd = $pdo->prepare('UPDATE products SET stock = 0 WHERE id = :id');
                $upd->execute([':id' => $pid]);
                $flashSuccess = 'Stok ditandai Habis (0). Produk otomatis tidak bisa dipesan.';
            } elseif ($mode === 'inc5') {
                $upd = $pdo->prepare('UPDATE products SET stock = stock + 5 WHERE id = :id');
                $upd->execute([':id' => $pid]);
                $flashSuccess = 'Stok ditambah +5.';
            } elseif ($mode === 'dec1') {
                $upd = $pdo->prepare('UPDATE products SET stock = GREATEST(0, stock - 1) WHERE id = :id');
                $upd->execute([':id' => $pid]);
                $flashSuccess = 'Stok dikurangi 1.';
            }
        } elseif ($action === 'update_product') {
            $tab = 'products';
            $pid = (int) ($_POST['product_id'] ?? 0);
            $price = max(0, (int) ($_POST['price'] ?? 0));
            $stock = max(0, (int) ($_POST['stock'] ?? 0));
            $isActive = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;

            if ($pid <= 0 || $price <= 0) {
                throw new RuntimeException('Harga produk harus lebih dari 0.');
            }
            $upd = $pdo->prepare(
                'UPDATE products SET price = :price, stock = :stock, is_active = :active WHERE id = :id'
            );
            $upd->execute([
                ':price'  => $price,
                ':stock'  => $stock,
                ':active' => $isActive,
                ':id'     => $pid,
            ]);
            $flashSuccess = 'Harga, stok, dan status menu berhasil disimpan.';
        } elseif ($action === 'delete_product') {
            $tab = 'products';
            $pid = (int) ($_POST['product_id'] ?? 0);
            if ($pid > 0) {
                $del = $pdo->prepare('DELETE FROM products WHERE id = :id');
                $del->execute([':id' => $pid]);
                $flashSuccess = 'Menu berhasil dihapus dari katalog.';
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $flashError = $e->getMessage();
    }
}

/* ---------- Fetch Stats ---------- */
$stats = [
    'total_orders'   => 0,
    'pending_orders' => 0,
    'pending_verify' => 0,
    'revenue'        => 0,
    'active_menu'    => 0,
];
$sRow = $pdo->query(
    "SELECT
        COUNT(*) AS total_orders,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_orders,
        SUM(CASE WHEN payment_status = 'pending_verification' THEN 1 ELSE 0 END) AS pending_verify,
        COALESCE(SUM(CASE WHEN status <> 'cancelled' THEN total_amount ELSE 0 END), 0) AS revenue
     FROM orders"
)->fetch();
if ($sRow) {
    $stats['total_orders'] = (int) $sRow['total_orders'];
    $stats['pending_orders'] = (int) $sRow['pending_orders'];
    $stats['pending_verify'] = (int) $sRow['pending_verify'];
    $stats['revenue'] = (int) $sRow['revenue'];
}
$mRow = $pdo->query('SELECT COUNT(*) AS cnt FROM products WHERE is_active = 1')->fetch();
$stats['active_menu'] = (int) ($mRow['cnt'] ?? 0);

// Metadata awal notifikasi admin (mencegah toast/suara massal saat muatan pertama)
$notifUnreadInit = 0;
$notifLatestIdInit = 0;
try {
    $nRow = $pdo->query('SELECT COALESCE(MAX(id), 0) AS max_id, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread_cnt FROM admin_notifications')->fetch();
    $notifLatestIdInit = (int) ($nRow['max_id'] ?? 0);
    $notifUnreadInit = (int) ($nRow['unread_cnt'] ?? 0);
} catch (Throwable $e) {
    // Jika tabel belum dimigrasikan, biarkan 0
}

/* ---------- Fetch Orders ---------- */
$statusFilter = (string) ($_GET['status'] ?? 'all');
$orderSql = 'SELECT * FROM orders';
$orderParams = [];
if ($statusFilter !== 'all' && isset(ORDER_STATUSES[$statusFilter])) {
    $orderSql .= ' WHERE status = :status';
    $orderParams[':status'] = $statusFilter;
}
$orderSql .= ' ORDER BY created_at DESC, id DESC LIMIT 100';
$ordersStmt = $pdo->prepare($orderSql);
$ordersStmt->execute($orderParams);
$orders = $ordersStmt->fetchAll();

$orderItemsByOrder = [];
if (count($orders) > 0) {
    $orderIds = array_column($orders, 'id');
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemsStmt = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($placeholders) ORDER BY id ASC");
    $itemsStmt->execute($orderIds);
    foreach ($itemsStmt->fetchAll() as $it) {
        $orderItemsByOrder[(int) $it['order_id']][] = $it;
    }
}

/* ---------- Fetch Products ---------- */
$products = $pdo->query('SELECT * FROM products ORDER BY sort_order ASC, id ASC')->fetchAll();
$stockOkCount = 0;
$stockLowCount = 0;
$stockOutCount = 0;
foreach ($products as $prodRow) {
    $st = (int) $prodRow['stock'];
    if ($st <= 0) {
        $stockOutCount++;
    } elseif ($st <= 5) {
        $stockLowCount++;
    } else {
        $stockOkCount++;
    }
}

/* ---------- Fetch Sales Report (when on reports tab) ---------- */
$salesReport = ($tab === 'reports') ? build_sales_report($pdo, $reportPeriod) : null;
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Dashboard Admin — <?= e(APP_NAME) ?></title>
  <link rel="icon" type="image/png" href="<?= e(base_url('assets/images/logo-tutu-bakes.png')) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
  <link rel="stylesheet" href="<?= e(base_url('assets/css/style.css?v=14')) ?>">
</head>
<body class="admin-body">
  <?php
  $sectionHeading = match ($tab) {
      'products' => ['title' => 'Kelola Menu & Stok', 'desc' => 'Atur harga, stok harian, status Habis, dan tambahkan varian baru.'],
      'reports'  => ['title' => 'Laporan Penjualan', 'desc' => 'Pantau pendapatan harian, mingguan, bulanan, produk terlaris, dan ekspor laporan.'],
      default    => ['title' => 'Daftar Pesanan', 'desc' => 'Kelola pesanan masuk dan perbarui status produksi pelanggan.'],
  };
  ?>
  <div class="admin-shell" id="adminShell">
    <!-- Mobile Topbar -->
    <div class="admin-mobile-bar">
      <a href="<?= e(base_url('admin/index.php')) ?>" class="admin-brand">
        <img src="<?= e(base_url('assets/images/logo-tutu-bakes.png')) ?>" alt="Logo">
        <div>
          <strong>Admin <?= e(APP_NAME) ?></strong>
          <small><?= e($sectionHeading['title']) ?></small>
        </div>
      </a>
      <button type="button" class="admin-drawer-btn" id="adminSidebarToggle" aria-label="Buka menu admin" aria-expanded="false" aria-controls="adminSidebar">
        <span></span><span></span><span></span>
      </button>
    </div>

    <!-- Backdrop for mobile drawer -->
    <div class="admin-sidebar-backdrop" id="adminSidebarBackdrop"></div>

    <!-- Left Sidebar -->
    <aside class="admin-sidebar" id="adminSidebar" aria-label="Navigasi Dashboard Admin">
      <div class="sidebar-top">
        <a href="<?= e(base_url('admin/index.php')) ?>" class="sidebar-brand">
          <img src="<?= e(base_url('assets/images/logo-tutu-bakes.png')) ?>" alt="Logo Tutu Bakes">
          <div>
            <strong>Tutu <em>Bakes</em></strong>
            <small>Panel Admin</small>
          </div>
        </a>

        <div class="sidebar-profile">
          <span class="sidebar-avatar" aria-hidden="true"><?= e(strtoupper(substr((string) ($admin['name'] ?? $admin['username']), 0, 1))) ?></span>
          <div>
            <strong><?= e($admin['name'] ?? $admin['username']) ?></strong>
            <small>Administrator</small>
          </div>
        </div>

        <nav class="sidebar-nav" aria-label="Menu Utama Admin">
          <span class="sidebar-nav-label">Menu Utama</span>

          <a href="<?= e(base_url('admin/index.php?tab=orders')) ?>" class="sidebar-link<?= $tab === 'orders' ? ' is-active' : '' ?>">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"></path>
              <rect x="9" y="3" width="6" height="4" rx="1"></rect>
              <path d="M9 12h6M9 16h4"></path>
            </svg>
            <span class="sidebar-link-text">Daftar Pesanan</span>
            <span class="sidebar-count<?= $stats['pending_orders'] > 0 ? ' is-alert' : '' ?>" title="<?= $stats['pending_orders'] ?> menunggu konfirmasi">
              <?= $stats['total_orders'] ?>
            </span>
          </a>

          <a href="<?= e(base_url('admin/index.php?tab=products')) ?>" class="sidebar-link<?= $tab === 'products' ? ' is-active' : '' ?>">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path>
              <polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline>
              <line x1="12" y1="22.08" x2="12" y2="12"></line>
            </svg>
            <span class="sidebar-link-text">Kelola Menu &amp; Stok</span>
            <span class="sidebar-count"><?= count($products) ?></span>
          </a>

          <a href="<?= e(base_url('admin/index.php?tab=reports&period=' . urlencode($reportPeriod))) ?>" class="sidebar-link<?= $tab === 'reports' ? ' is-active' : '' ?>">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="18" y1="20" x2="18" y2="10"></line>
              <line x1="12" y1="20" x2="12" y2="4"></line>
              <line x1="6" y1="20" x2="6" y2="14"></line>
            </svg>
            <span class="sidebar-link-text">Laporan Penjualan</span>
          </a>
        </nav>
      </div>

      <div class="sidebar-bottom">
        <a href="<?= e(base_url('index.php')) ?>" class="sidebar-link sidebar-link-muted" target="_blank" rel="noopener">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path>
            <polyline points="15 3 21 3 21 9"></polyline>
            <line x1="10" y1="14" x2="21" y2="3"></line>
          </svg>
          <span class="sidebar-link-text">Lihat Toko</span>
        </a>

        <form method="post" action="<?= e(base_url('admin/logout.php')) ?>" style="margin:0;">
          <?= csrf_field() ?>
          <button type="submit" class="sidebar-link sidebar-link-logout">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
              <polyline points="16 17 21 12 16 7"></polyline>
              <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg>
            <span class="sidebar-link-text">Logout</span>
          </button>
        </form>
        <div class="checkerboard-divider checkerboard-divider-sm" aria-hidden="true" style="margin-top:12px;opacity:0.45;"></div>
      </div>
    </aside>

    <!-- Main Content -->
    <main class="admin-content">
      <div class="admin-content-head">
        <div>
          <h1><?= e($sectionHeading['title']) ?></h1>
          <p><?= e($sectionHeading['desc']) ?></p>
        </div>

        <div class="admin-head-tools">
          <button type="button" class="notif-toggle-btn" id="notifSoundToggle" aria-pressed="false">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon>
              <path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path>
              <path d="M19.07 4.93a10 10 0 0 1 0 14.14"></path>
            </svg>
            <span class="notif-toggle-label">Aktifkan Suara &amp; Notifikasi</span>
          </button>

          <div class="notif-bell-wrap">
            <button type="button" class="notif-bell-btn" id="notifBellBtn" aria-label="Notifikasi Admin" aria-expanded="false" aria-controls="notifDropdown">
              <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
              </svg>
              <span class="notif-badge<?= $notifUnreadInit <= 0 ? ' is-hidden' : '' ?>" id="notifBadge"><?= $notifUnreadInit > 99 ? '99+' : $notifUnreadInit ?></span>
            </button>

            <div class="notif-dropdown" id="notifDropdown" role="region" aria-label="Daftar Notifikasi Terbaru">
              <div class="notif-dropdown-head">
                <strong>Notifikasi Masuk</strong>
                <button type="button" class="notif-mark-all" id="notifMarkAllBtn">Tandai Semua Dibaca</button>
              </div>
              <div class="notif-list" id="notifList">
                <div class="notif-empty">Memuat notifikasi...</div>
              </div>
            </div>
          </div>

          <span class="admin-date-pill"><?= e(format_datetime_id(date('Y-m-d H:i:s'))) ?></span>
        </div>
      </div>

      <!-- Banner Pembaruan Pesanan Otomatis -->
      <div class="order-update-banner is-hidden" id="orderUpdateBanner" role="status">
        <span><strong>Ada pembaruan pesanan baru!</strong> Muat ulang tabel untuk melihat data terbaru tanpa kehilangan konteks.</span>
        <button type="button" class="btn btn-primary btn-sm" onclick="window.location.reload()">Muat Ulang Tabel</button>
      </div>

      <?php if ($flashSuccess !== null): ?>
        <div class="alert alert-success mb-4" role="status"><?= e($flashSuccess) ?></div>
      <?php endif; ?>
      <?php if ($flashError !== null): ?>
        <div class="alert alert-error mb-4" role="alert"><?= e($flashError) ?></div>
      <?php endif; ?>

      <!-- Stats -->
      <div class="stats-grid">
        <div class="stat-card">
          <span>Total Pesanan</span>
          <strong><?= $stats['total_orders'] ?></strong>
        </div>
        <div class="stat-card">
          <span>Menunggu Verifikasi</span>
          <strong style="color:#8A3F13;" id="pendingVerifyStat"><?= $stats['pending_verify'] ?></strong>
        </div>
        <div class="stat-card">
          <span>Omzet Aktif</span>
          <strong><?= e(format_rupiah($stats['revenue'])) ?></strong>
        </div>
        <div class="stat-card">
          <span>Menu Aktif</span>
          <strong style="color:var(--sage-700);"><?= $stats['active_menu'] ?></strong>
        </div>
      </div>

    <?php if ($tab === 'orders'): ?>
      <!-- Filter Status -->
      <div class="filter-pills mb-4">
        <a href="<?= e(base_url('admin/index.php?tab=orders&status=all')) ?>" class="filter-pill<?= $statusFilter === 'all' ? ' is-active' : '' ?>">Semua</a>
        <?php foreach (ORDER_STATUSES as $sKey => $sMeta): ?>
          <a href="<?= e(base_url('admin/index.php?tab=orders&status=' . $sKey)) ?>" class="filter-pill<?= $statusFilter === $sKey ? ' is-active' : '' ?>"><?= e($sMeta['label']) ?></a>
        <?php endforeach; ?>
      </div>

      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Kode &amp; Waktu</th>
              <th>Pelanggan</th>
              <th>Metode &amp; Detail</th>
              <th>Item Pesanan</th>
              <th>Total</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (count($orders) === 0): ?>
              <tr>
                <td colspan="6" style="text-align:center;padding:36px;color:var(--ink-muted);">
                  Belum ada pesanan untuk filter ini.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($orders as $ord):
                $oid = (int) $ord['id'];
                $meta = status_meta((string) $ord['status']);
                $payMethodKey = (string) ($ord['payment_method'] ?? 'transfer');
                $payEwProvider = $ord['ewallet_provider'] ?? null;
                $payBkProvider = $ord['bank_provider'] ?? null;
                $isOnlinePay = in_array($payMethodKey, ['transfer', 'ewallet'], true);
                $payStatusKey = (string) ($ord['payment_status'] ?? 'unpaid');
                $payStatusMeta = payment_status_meta($payStatusKey);
                $proofUrl = payment_proof_admin_url($ord['payment_proof'] ?? null, $oid);
                $proofPayload = [
                    'order_id'             => $oid,
                    'order_code'           => (string) $ord['order_code'],
                    'customer_name'        => (string) $ord['customer_name'],
                    'sender_name'          => (string) ($ord['sender_name'] ?: $ord['customer_name']),
                    'formatted_total'      => format_rupiah((int) $ord['total_amount']),
                    'payment_status'       => $payStatusKey,
                    'payment_status_label' => $payStatusMeta['label'],
                    'payment_status_badge' => $payStatusMeta['badge'],
                    'payment_proof_url'    => $proofUrl,
                    'type'                 => $proofUrl ? 'payment_proof_uploaded' : 'new_order',
                ];
              ?>
                <tr>
                  <td>
                    <strong class="history-code"><?= e((string) $ord['order_code']) ?></strong>
                    <div class="text-sm text-muted"><?= e(format_datetime_id((string) $ord['created_at'])) ?></div>
                  </td>
                  <td>
                    <strong><?= e((string) $ord['customer_name']) ?></strong>
                    <div class="text-sm text-muted mt-2"><?= e((string) $ord['customer_phone']) ?></div>
                  </td>
                  <td>
                    <strong><?= $ord['fulfillment_type'] === 'delivery' ? 'Delivery' : 'Pickup' ?></strong>
                    <div class="text-sm" style="color:var(--sage-700);font-weight:700;">
                      Bayar: <?= e(format_payment_label($payMethodKey, $payEwProvider, $payBkProvider)) ?>
                    </div>
                    <?php if ($isOnlinePay): ?>
                      <div class="mt-2">
                        <span class="status-badge <?= e($payStatusMeta['badge']) ?>"><?= e($payStatusMeta['label']) ?></span>
                      </div>
                      <?php if (!empty($ord['sender_name'])): ?>
                        <div class="text-sm text-muted mt-2">Pengirim: <?= e((string) $ord['sender_name']) ?></div>
                      <?php endif; ?>
                      <?php if ($proofUrl): ?>
                        <div class="mt-2">
                          <button type="button" class="btn btn-sage btn-sm js-open-proof" data-proof-json='<?= e(json_encode($proofPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>'>
                            Lihat Bukti
                          </button>
                        </div>
                      <?php endif; ?>
                    <?php endif; ?>
                    <?php if (!empty($ord['pickup_datetime'])): ?>
                      <div class="text-sm text-muted mt-2">Jadwal: <?= e((string) $ord['pickup_datetime']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($ord['delivery_address'])): ?>
                      <div class="text-sm text-muted"><?= e((string) $ord['delivery_address']) ?></div>
                    <?php endif; ?>
                    <?php
                      $hasOrdLoc = ($ord['delivery_lat'] !== null && $ord['delivery_lng'] !== null);
                      $ordLiveActive = ((int) ($ord['live_location_active'] ?? 0)) === 1;
                    ?>
                    <?php if ($ord['fulfillment_type'] === 'delivery' && $hasOrdLoc): ?>
                      <div class="mt-2" style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                        <span class="loc-status-pill <?= $ordLiveActive ? 'is-live' : 'is-pinned' ?>">
                          <?= $ordLiveActive ? 'Live Aktif' : 'Titik Lokasi' ?>
                        </span>
                        <button type="button" class="btn btn-secondary btn-sm js-open-location"
                          data-order-id="<?= $oid ?>"
                          data-order-code="<?= e((string) $ord['order_code']) ?>">
                          Pantau Lokasi
                        </button>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($ord['notes'])): ?>
                      <div class="text-sm" style="color:var(--choco-700);"><em>Catatan: <?= e((string) $ord['notes']) ?></em></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <ul class="admin-items-list">
                      <?php foreach ($orderItemsByOrder[$oid] ?? [] as $it): ?>
                        <li><?= e((string) $it['product_name']) ?> &times; <?= (int) $it['quantity'] ?> (<?= e(format_rupiah((int) $it['line_total'])) ?>)</li>
                      <?php endforeach; ?>
                    </ul>
                  </td>
                  <td>
                    <strong><?= e(format_rupiah((int) $ord['total_amount'])) ?></strong>
                    <?php if ((int) $ord['delivery_fee'] > 0): ?>
                      <div class="text-sm text-muted">Termasuk ongkir</div>
                    <?php endif; ?>
                    <?php if ((int) ($ord['unique_code'] ?? 0) > 0): ?>
                      <div class="text-sm text-muted">Kode unik: +<?= sprintf('%03d', (int) $ord['unique_code']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="status-badge <?= e($meta['badge']) ?> mb-3"><?= e($meta['label']) ?></span>
                    <form method="post" action="<?= e(base_url('admin/index.php?tab=orders&status=' . $statusFilter)) ?>" class="inline-form mt-2">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="update_order_status">
                      <input type="hidden" name="order_id" value="<?= $oid ?>">
                      <select name="status" class="select-compact" aria-label="Ubah status pesanan">
                        <?php foreach (ORDER_STATUSES as $sKey => $sMeta): ?>
                          <option value="<?= e($sKey) ?>"<?= $ord['status'] === $sKey ? ' selected' : '' ?>><?= e($sMeta['label']) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <button type="submit" class="btn btn-primary btn-sm">Simpan</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    <?php elseif ($tab === 'products'): ?>
      <!-- Ringkasan Status Stok -->
      <div class="stock-summary-strip">
        <span class="status-badge status-ready">Tersedia: <?= $stockOkCount ?> menu</span>
        <span class="status-badge status-pending">Menipis (&le; 5): <?= $stockLowCount ?> menu</span>
        <span class="status-badge status-cancelled">Habis (0): <?= $stockOutCount ?> menu</span>
      </div>

      <!-- Tambah Produk Baru -->
      <div class="panel mb-4">
        <h2 class="panel-title">Tambah Menu Baru</h2>
        <p class="panel-subtitle">Foto opsional (JPG/PNG/WEBP, maks. 3 MB). Jika kosong, menggunakan logo Tutu Bakes.</p>

        <form method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" enctype="multipart/form-data" class="form-stack">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="add_product">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pName">Nama Menu <span class="req">*</span></label>
              <input type="text" id="pName" name="name" class="form-control" placeholder="Contoh: Brownies Keju Panggang" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="pCat">Kategori</label>
              <select id="pCat" name="category" class="form-control">
                <?php foreach (PRODUCT_CATEGORIES as $slug => $label): ?>
                  <option value="<?= e($slug) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pPrice">Harga (Rp) <span class="req">*</span></label>
              <input type="number" id="pPrice" name="price" class="form-control" min="1000" step="500" placeholder="70000" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="pStock">Stok Awal <span class="req">*</span></label>
              <input type="number" id="pStock" name="stock" class="form-control" min="0" value="10" required>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pServing">Info Ukuran / Isi</label>
              <input type="text" id="pServing" name="serving_info" class="form-control" placeholder="Contoh: Loyang 20×10 cm">
            </div>
            <div class="form-group">
              <label class="form-label" for="pBadge">Label Badge (opsional)</label>
              <input type="text" id="pBadge" name="badge" class="form-control" placeholder="Contoh: Baru / Favorit">
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pFlavor">Varian Rasa</label>
              <input type="text" id="pFlavor" name="flavor_info" class="form-control" placeholder="Contoh: Dark Chocolate · Keju Panggang">
            </div>
            <div class="form-group">
              <label class="form-label" for="pShelf">Daya Tahan</label>
              <input type="text" id="pShelf" name="shelf_life" class="form-control" placeholder="Contoh: 5 hari suhu ruang · 14 hari kulkas">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="pDesc">Deskripsi Singkat</label>
            <textarea id="pDesc" name="description" class="form-control" placeholder="Ceritakan cita rasa dan tekstur menu ini..."></textarea>
          </div>
          <div class="form-group">
            <label class="form-label" for="pImage">Foto Produk</label>
            <input type="file" id="pImage" name="image" class="form-control" accept="image/jpeg,image/png,image/webp">
          </div>
          <div>
            <button type="submit" class="btn btn-primary">+ Simpan Menu Baru</button>
          </div>
        </form>
      </div>

      <!-- Tabel Produk -->
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Foto</th>
              <th>Menu</th>
              <th>Harga (Rp)</th>
              <th>Manajemen Stok</th>
              <th>Status</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($products as $p):
              $pid = (int) $p['id'];
              $pStock = (int) $p['stock'];
              $formId = 'prodForm' . $pid;
              $stockBadgeClass = $pStock <= 0 ? 'status-cancelled' : ($pStock <= 5 ? 'status-pending' : 'status-ready');
              $stockBadgeText = $pStock <= 0 ? 'Habis' : ($pStock <= 5 ? 'Menipis' : 'Tersedia');
            ?>
              <tr>
                <td>
                  <img src="<?= e(product_image_url((string) $p['image_path'])) ?>" alt="<?= e((string) $p['name']) ?>" class="table-thumb">
                </td>
                <td>
                  <strong>
                    <a href="<?= e(base_url('produk.php?slug=' . urlencode((string) $p['slug']))) ?>" target="_blank" rel="noopener" style="text-decoration:underline;text-underline-offset:2px;">
                      <?= e((string) $p['name']) ?>
                    </a>
                  </strong>
                  <div class="text-sm text-muted"><?= e((string) $p['category_label']) ?><?= !empty($p['serving_info']) ? ' · ' . e((string) $p['serving_info']) : '' ?></div>
                  <div class="mt-2"><span class="status-badge <?= e($stockBadgeClass) ?>"><?= e($stockBadgeText) ?></span></div>
                </td>
                <td>
                  <input type="number" name="price" form="<?= e($formId) ?>" class="input-compact" style="width:105px;" min="1000" step="500" value="<?= (int) $p['price'] ?>" required>
                </td>
                <td>
                  <input type="number" name="stock" form="<?= e($formId) ?>" class="input-compact" style="width:74px;" min="0" value="<?= $pStock ?>" required>
                  <div class="quick-stock-group">
                    <form method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" style="margin:0;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="adjust_stock">
                      <input type="hidden" name="product_id" value="<?= $pid ?>">
                      <input type="hidden" name="mode" value="dec1">
                      <button type="submit" class="btn-micro" title="Kurangi 1 stok">&minus;1</button>
                    </form>
                    <form method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" style="margin:0;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="adjust_stock">
                      <input type="hidden" name="product_id" value="<?= $pid ?>">
                      <input type="hidden" name="mode" value="inc5">
                      <button type="submit" class="btn-micro" title="Tambah 5 stok">+5</button>
                    </form>
                    <form method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" style="margin:0;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="adjust_stock">
                      <input type="hidden" name="product_id" value="<?= $pid ?>">
                      <input type="hidden" name="mode" value="zero">
                      <button type="submit" class="btn-micro is-zero" title="Tandai habis">Habis</button>
                    </form>
                  </div>
                </td>
                <td>
                  <select name="is_active" form="<?= e($formId) ?>" class="select-compact">
                    <option value="1"<?= (int) $p['is_active'] === 1 ? ' selected' : '' ?>>Aktif</option>
                    <option value="0"<?= (int) $p['is_active'] === 0 ? ' selected' : '' ?>>Nonaktif</option>
                  </select>
                </td>
                <td>
                  <div class="inline-form">
                    <form id="<?= e($formId) ?>" method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" style="margin:0;">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="update_product">
                      <input type="hidden" name="product_id" value="<?= $pid ?>">
                      <button type="submit" class="btn btn-sage btn-sm">Simpan</button>
                    </form>
                    <form method="post" action="<?= e(base_url('admin/index.php?tab=products')) ?>" style="margin:0;" onsubmit="return confirm('Hapus menu ini?');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete_product">
                      <input type="hidden" name="product_id" value="<?= $pid ?>">
                      <button type="submit" class="btn btn-danger-outline btn-sm">Hapus</button>
                    </form>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else:
      $rSummary = $salesReport['summary'];
      $rSeries = $salesReport['series'];
      $rTop = $salesReport['top_products'];
      $rOrders = $salesReport['orders'];
      $maxRev = 0;
      foreach ($rSeries as $sr) {
          if ((int) $sr['revenue'] > $maxRev) {
              $maxRev = (int) $sr['revenue'];
          }
      }
      $maxQty = count($rTop) > 0 ? max(1, (int) $rTop[0]['qty_sold']) : 1;
    ?>
      <!-- Laporan Penjualan Toolbar -->
      <div class="report-toolbar">
        <div class="filter-pills">
          <?php foreach (['daily' => 'Harian (7 Hari)', 'weekly' => 'Mingguan (8 Minggu)', 'monthly' => 'Bulanan (12 Bulan)', 'all' => 'Semua Waktu'] as $pKey => $pLbl): ?>
            <a href="<?= e(base_url('admin/index.php?tab=reports&period=' . $pKey)) ?>" class="filter-pill<?= $reportPeriod === $pKey ? ' is-active' : '' ?>"><?= e($pLbl) ?></a>
          <?php endforeach; ?>
        </div>

        <div class="report-export-actions">
          <a href="<?= e(base_url('admin/export_report.php?period=' . urlencode($reportPeriod) . '&format=excel')) ?>" class="btn btn-sage btn-sm">
            Unduh Excel (.xls)
          </a>
          <a href="<?= e(base_url('admin/export_report.php?period=' . urlencode($reportPeriod) . '&format=pdf')) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">
            Unduh / Cetak PDF
          </a>
        </div>
      </div>

      <!-- KPI Periode -->
      <div class="stats-grid">
        <div class="stat-card">
          <span>Total Pendapatan (<?= e($salesReport['period']['short']) ?>)</span>
          <strong style="color:var(--sage-700);"><?= e(format_rupiah($rSummary['total_revenue'])) ?></strong>
        </div>
        <div class="stat-card">
          <span>Total Pesanan Selesai</span>
          <strong><?= $rSummary['completed_orders'] ?></strong>
        </div>
        <div class="stat-card">
          <span>Pesanan Aktif (Non-Batal)</span>
          <strong><?= $rSummary['active_orders'] ?></strong>
        </div>
        <div class="stat-card">
          <span>Rata-rata / Pesanan</span>
          <strong><?= e(format_rupiah($rSummary['avg_order_value'])) ?></strong>
        </div>
      </div>

      <!-- Grafik Tren Penjualan -->
      <div class="panel mb-4">
        <h2 class="panel-title">Grafik Penjualan — <?= e($salesReport['period']['label']) ?></h2>
        <p class="panel-subtitle">Menampilkan total pendapatan pesanan non-batal per <?= strtolower(e($salesReport['period']['short'])) ?>.</p>

        <?php if (count($rSeries) === 0): ?>
          <div class="empty-state" style="padding:36px 20px;">
            <h3>Belum ada data penjualan</h3>
            <p>Setelah pesanan masuk pada periode ini, grafik pendapatan otomatis tampil di sini.</p>
          </div>
        <?php else: ?>
          <div class="report-chart" role="img" aria-label="Grafik batang pendapatan penjualan">
            <?php foreach ($rSeries as $sr):
              $rev = (int) $sr['revenue'];
              $pct = $maxRev > 0 ? max(4, (int) round(($rev / $maxRev) * 100)) : 4;
              $shortVal = $rev >= 1000000 ? number_format($rev / 1000000, 1, ',', '.') . 'jt' : number_format($rev / 1000, 0, ',', '.') . 'rb';
            ?>
              <div class="chart-bar-col" title="<?= e((string) $sr['bucket_label']) ?>: <?= e(format_rupiah($rev)) ?> (<?= (int) $sr['orders_count'] ?> pesanan)">
                <span class="chart-bar-value"><?= e($shortVal) ?></span>
                <div class="chart-bar-track">
                  <div class="chart-bar-fill" style="height:<?= $pct ?>%;"></div>
                </div>
                <span class="chart-bar-label"><?= e((string) $sr['bucket_label']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <!-- Produk Paling Laris -->
      <div class="panel mb-4">
        <h2 class="panel-title">Produk Paling Laris</h2>
        <p class="panel-subtitle">Peringkat menu berdasarkan jumlah item terjual pada periode <?= e($salesReport['period']['label']) ?>.</p>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th style="width:60px;">#</th>
                <th>Produk</th>
                <th>Kategori</th>
                <th>Qty Terjual</th>
                <th>Proporsi</th>
                <th>Total Omzet</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($rTop) === 0): ?>
                <tr>
                  <td colspan="6" style="text-align:center;padding:28px;color:var(--ink-muted);">
                    Belum ada penjualan produk pada periode ini.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($rTop as $idx => $tp):
                  $barPct = max(6, (int) round(((int) $tp['qty_sold'] / $maxQty) * 100));
                ?>
                  <tr>
                    <td><span class="rank-badge<?= $idx < 3 ? ' is-top' : '' ?>"><?= $idx + 1 ?></span></td>
                    <td>
                      <div style="display:flex;align-items:center;gap:10px;">
                        <img src="<?= e(product_image_url((string) $tp['image_path'])) ?>" alt="" class="table-thumb" style="width:40px;height:40px;">
                        <strong><?= e((string) $tp['product_name']) ?></strong>
                      </div>
                    </td>
                    <td><?= e((string) $tp['category_label']) ?></td>
                    <td><strong><?= (int) $tp['qty_sold'] ?> pcs</strong></td>
                    <td>
                      <span class="progress-inline"><span style="width:<?= $barPct ?>%;"></span></span>
                    </td>
                    <td><strong style="color:var(--sage-700);"><?= e(format_rupiah((int) $tp['revenue'])) ?></strong></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Ringkasan Periode & Transaksi -->
      <div class="panel">
        <h2 class="panel-title">Rincian Transaksi (<?= count($rOrders) ?>)</h2>
        <p class="panel-subtitle">Dibatalkan: <?= $rSummary['cancelled_orders'] ?> pesanan · Pendapatan pesanan selesai: <?= e(format_rupiah($rSummary['completed_revenue'])) ?></p>

        <div class="table-wrap">
          <table class="data-table">
            <thead>
              <tr>
                <th>Kode</th>
                <th>Waktu</th>
                <th>Pelanggan</th>
                <th>Pembayaran</th>
                <th>Item</th>
                <th>Total</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($rOrders) === 0): ?>
                <tr>
                  <td colspan="7" style="text-align:center;padding:28px;color:var(--ink-muted);">
                    Belum ada transaksi pada periode ini.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($rOrders as $ord):
                  $oMeta = status_meta((string) $ord['status']);
                ?>
                  <tr>
                    <td><strong class="history-code"><?= e((string) $ord['order_code']) ?></strong></td>
                    <td><?= e(format_datetime_id((string) $ord['created_at'])) ?></td>
                    <td><?= e((string) $ord['customer_name']) ?></td>
                    <td><?= e(payment_meta((string) ($ord['payment_method'] ?? 'transfer'))['label']) ?></td>
                    <td><?= (int) $ord['total_items'] ?></td>
                    <td><strong><?= e(format_rupiah((int) $ord['total_amount'])) ?></strong></td>
                    <td><span class="status-badge <?= e($oMeta['badge']) ?>"><?= e($oMeta['label']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
    </main>
  </div>

  <!-- Modal Preview & Verifikasi Bukti Transfer -->
  <div class="proof-modal-backdrop" id="proofModalBackdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="proofModalTitle">
    <div class="proof-modal">
      <div class="proof-modal-head">
        <h2 id="proofModalTitle">Verifikasi Bukti Transfer</h2>
        <button type="button" class="proof-modal-close" id="proofModalClose" aria-label="Tutup modal">&times;</button>
      </div>
      <div class="proof-modal-body">
        <div class="proof-modal-meta">
          <div><span>Kode Pesanan</span><strong class="history-code" id="proofModalCode">-</strong></div>
          <div><span>Nama Pengirim</span><strong id="proofModalSender">-</strong></div>
          <div><span>Nominal Dicek (m-Banking)</span><strong style="color:var(--sage-700);font-size:1.15rem;" id="proofModalAmount">-</strong></div>
          <div><span>Status Bayar</span><span class="status-badge status-pending" id="proofModalStatus">-</span></div>
        </div>

        <div class="proof-modal-img-wrap is-hidden" id="proofModalImgWrap">
          <img id="proofModalImg" alt="Foto bukti transfer pelanggan">
        </div>
        <div class="alert alert-info is-hidden" id="proofModalNoImg">
          Pelanggan belum mengunggah bukti transfer untuk pesanan ini.
        </div>

        <div class="proof-modal-actions is-hidden" id="proofModalActions">
          <form method="post" action="<?= e(base_url('admin/index.php?tab=orders&status=' . urlencode($statusFilter))) ?>" id="proofVerifyForm" style="margin:0;flex:1;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="verify_payment">
            <input type="hidden" name="order_id" id="proofVerifyOrderId" value="">
            <button type="submit" class="btn btn-sage btn-block">Terima Pembayaran</button>
          </form>
          <form method="post" action="<?= e(base_url('admin/index.php?tab=orders&status=' . urlencode($statusFilter))) ?>" id="proofRejectForm" style="margin:0;" onsubmit="return confirm('Tolak bukti transfer ini? Pelanggan dapat mengunggah ulang.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reject_payment">
            <input type="hidden" name="order_id" id="proofRejectOrderId" value="">
            <button type="submit" class="btn btn-danger-outline">Tolak Bukti</button>
          </form>
        </div>
      </div>
    </div>
  </div>

  <!-- Modal Pantau Live Location Pelanggan -->
  <div class="proof-modal-backdrop" id="locModalBackdrop" aria-hidden="true" role="dialog" aria-modal="true" aria-labelledby="locModalTitle">
    <div class="proof-modal" style="max-width:640px;">
      <div class="proof-modal-head">
        <h2 id="locModalTitle">Pantau Live Location Pengiriman</h2>
        <button type="button" class="proof-modal-close" id="locModalClose" aria-label="Tutup modal">&times;</button>
      </div>
      <div class="proof-modal-body">
        <div class="proof-modal-meta">
          <div><span>Kode Pesanan</span><strong class="history-code" id="locModalCode">-</strong></div>
          <div><span>Pelanggan</span><strong id="locModalCustomer">-</strong></div>
          <div><span>Status Lokasi</span><span class="loc-status-pill" id="locModalPill">-</span></div>
          <div><span>Pembaruan Terakhir</span><strong id="locModalUpdated" class="text-sm">-</strong></div>
        </div>
        <p class="text-sm text-muted" id="locModalAddress">-</p>
        <div class="live-loc-map" id="adminLiveLocMap" style="height:300px;"></div>
        <div class="proof-modal-actions" style="justify-content:space-between;align-items:center;">
          <span class="text-sm" id="locModalCoords" style="font-family:ui-monospace,monospace;font-weight:700;">-</span>
          <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm" id="locModalMapsLink">Buka di Google Maps &nearr;</a>
        </div>
      </div>
    </div>
  </div>

  <!-- Toast Stack Pojok Kanan Bawah -->
  <div class="admin-toast-stack" id="adminToastStack" aria-live="polite" aria-atomic="true"></div>

  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin="" defer></script>
  <script>
    window.ADMIN_NOTIF_CONFIG = {
      baseUrl: <?= json_encode(BASE_URL) ?>,
      csrfToken: <?= json_encode(csrf_token()) ?>,
      initialLatestId: <?= (int) $notifLatestIdInit ?>,
      initialUnread: <?= (int) $notifUnreadInit ?>,
      pageTitleBase: 'Dashboard Admin — <?= e(APP_NAME) ?>'
    };

    (function () {
      const btn = document.getElementById('adminSidebarToggle');
      const sidebar = document.getElementById('adminSidebar');
      const backdrop = document.getElementById('adminSidebarBackdrop');
      if (!btn || !sidebar || !backdrop) return;

      function setOpen(open) {
        sidebar.classList.toggle('is-open', open);
        backdrop.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', String(open));
      }

      btn.addEventListener('click', () => setOpen(!sidebar.classList.contains('is-open')));
      backdrop.addEventListener('click', () => setOpen(false));
      sidebar.querySelectorAll('a').forEach((a) => a.addEventListener('click', () => setOpen(false)));
    })();

    // Admin Live Location Monitor Modal (polling tiap 5 detik saat modal terbuka)
    (function () {
      const backdrop = document.getElementById('locModalBackdrop');
      const closeBtn = document.getElementById('locModalClose');
      const codeEl = document.getElementById('locModalCode');
      const custEl = document.getElementById('locModalCustomer');
      const pillEl = document.getElementById('locModalPill');
      const updEl = document.getElementById('locModalUpdated');
      const addrEl = document.getElementById('locModalAddress');
      const coordsEl = document.getElementById('locModalCoords');
      const mapsLink = document.getElementById('locModalMapsLink');
      const mapEl = document.getElementById('adminLiveLocMap');
      if (!backdrop || !mapEl) return;

      let mapObj = null;
      let markerObj = null;
      let pollId = null;
      let currentOrderId = 0;

      async function refreshLocation() {
        if (!currentOrderId) return;
        try {
          const res = await fetch(<?= json_encode(base_url('api/location.php')) ?> + '?order_id=' + encodeURIComponent(currentOrderId), { cache: 'no-store' });
          const d = await res.json();
          if (!d || !d.ok) return;

          codeEl.textContent = d.order_code || '-';
          custEl.textContent = d.customer_name || '-';
          addrEl.textContent = d.delivery_address || 'Alamat belum diisi.';
          updEl.textContent = d.location_updated_label || '-';

          if (d.has_location) {
            pillEl.textContent = d.live_location_active ? 'Live Aktif' : 'Titik Tersimpan';
            pillEl.className = 'loc-status-pill ' + (d.live_location_active ? 'is-live' : 'is-pinned');
            coordsEl.textContent = Number(d.delivery_lat).toFixed(6) + ', ' + Number(d.delivery_lng).toFixed(6);
            mapsLink.href = d.maps_url || '#';
            mapsLink.classList.remove('is-hidden');

            if (typeof window.L !== 'undefined') {
              if (!mapObj) {
                mapObj = window.L.map(mapEl).setView([d.delivery_lat, d.delivery_lng], 16);
                window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                  attribution: '&copy; OpenStreetMap',
                  maxZoom: 19,
                }).addTo(mapObj);
                markerObj = window.L.marker([d.delivery_lat, d.delivery_lng]).addTo(mapObj);
              } else {
                mapObj.setView([d.delivery_lat, d.delivery_lng], Math.max(mapObj.getZoom(), 15));
                markerObj.setLatLng([d.delivery_lat, d.delivery_lng]);
              }
              setTimeout(() => mapObj.invalidateSize(), 120);
            }
          } else {
            pillEl.textContent = 'Belum Dibagikan';
            pillEl.className = 'loc-status-pill';
            coordsEl.textContent = '-';
            mapsLink.classList.add('is-hidden');
          }
        } catch (_) {}
      }

      function closeModal() {
        backdrop.classList.remove('is-open');
        backdrop.setAttribute('aria-hidden', 'true');
        currentOrderId = 0;
        if (pollId) {
          clearInterval(pollId);
          pollId = null;
        }
      }

      document.querySelectorAll('.js-open-location').forEach((btn) => {
        btn.addEventListener('click', () => {
          currentOrderId = Number(btn.dataset.orderId || 0);
          backdrop.classList.add('is-open');
          backdrop.setAttribute('aria-hidden', 'false');
          refreshLocation();
          if (pollId) clearInterval(pollId);
          pollId = setInterval(refreshLocation, 5000);
        });
      });

      if (closeBtn) closeBtn.addEventListener('click', closeModal);
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModal();
      });
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeModal();
      });
    })();
  </script>
  <script src="<?= e(base_url('assets/js/admin-notifications.js?v=11')) ?>" defer></script>
</body>
</html>
