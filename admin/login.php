<?php
/**
 * Halaman Login Admin Tutu Bakes (session + bcrypt + CSRF).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/rate_limit.php';
require_once __DIR__ . '/../config/db.php';

if (is_admin_logged_in()) {
    redirect_to('admin/index.php');
}

$error = null;
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $rlKey = rate_limit_client_ip() . '|' . strtolower($username);
    $rlStatus = rate_limit_check('admin_login', $rlKey, 5, 900);

    if (!$rlStatus['allowed']) {
        $waitMin = max(1, (int) ceil($rlStatus['retry_after'] / 60));
        $error = "Terlalu banyak percobaan login gagal. Coba lagi dalam {$waitMin} menit.";
    } elseif ($username === '' || $password === '') {
        $error = 'Masukkan username dan password admin.';
    } else {
        try {
            $pdo = get_db();
            $stmt = $pdo->prepare(
                'SELECT id, username, name, password_hash
                 FROM admins
                 WHERE username = :username
                 LIMIT 1'
            );
            $stmt->execute([':username' => $username]);
            $admin = $stmt->fetch();

            if ($admin && password_verify($password, (string) $admin['password_hash'])) {
                rate_limit_clear('admin_login', $rlKey);
                admin_login($admin);
                redirect_to('admin/index.php');
            } else {
                rate_limit_hit('admin_login', $rlKey, 5, 900);
                $error = 'Username atau password tidak sesuai.';
            }
        } catch (Throwable $e) {
            $error = 'Tidak dapat terhubung ke database.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title>Login Admin — <?= e(APP_NAME) ?></title>
  <link rel="icon" type="image/png" href="<?= e(base_url('assets/images/logo-tutu-bakes.png')) ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Caveat:wght@700&family=Playfair+Display:wght@700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= e(base_url('assets/css/style.css?v=14')) ?>">
</head>
<body class="admin-body">
  <div class="admin-auth-wrap">
    <div class="admin-auth-card">
      <div style="text-align:center;margin-bottom:22px;">
        <img
          src="<?= e(base_url('assets/images/logo-tutu-bakes.png')) ?>"
          alt="Logo Tutu Bakes"
          class="brand-logo"
          style="width:72px;height:72px;margin:0 auto 12px;"
        >
        <span class="eyebrow" style="margin-bottom:10px;">Khusus Admin</span>
        <h1 style="font-family:var(--font-serif);font-size:1.6rem;">Login Admin <?= e(APP_NAME) ?></h1>
        <p class="text-sm text-muted mt-2">Akses terbatas hanya untuk pengelola toko.</p>
      </div>

      <div class="admin-feature-pills" aria-label="Fitur khusus admin">
        <span>Manajemen Stok</span>
        <span>Pesanan Masuk</span>
        <span>Laporan Penjualan</span>
        <span>Export Excel &amp; PDF</span>
      </div>

      <?php if ($error !== null): ?>
        <div class="alert alert-error mb-3" role="alert"><?= e($error) ?></div>
      <?php endif; ?>

      <form method="post" action="<?= e(base_url('admin/login.php')) ?>" class="form-stack">
        <?= csrf_field() ?>
        <div class="form-group">
          <label class="form-label" for="username">Username</label>
          <input type="text" id="username" name="username" class="form-control" value="<?= e($username) ?>" required autofocus autocomplete="username" placeholder="Masukkan username admin">
        </div>
        <div class="form-group">
          <label class="form-label" for="password">Password</label>
          <div class="password-field-wrap">
            <input type="password" id="password" name="password" class="form-control" required autocomplete="current-password" placeholder="Masukkan password">
            <button type="button" class="password-toggle" id="togglePwdBtn" aria-label="Tampilkan password">Lihat</button>
          </div>
        </div>
        <button type="submit" class="btn btn-primary btn-block mt-2">Masuk ke Dashboard Admin</button>
      </form>

      <p class="text-sm text-muted mt-4" style="text-align:center;">
        <a href="<?= e(base_url('index.php')) ?>" style="color:var(--choco-800);font-weight:600;text-decoration:underline;">&larr; Kembali ke Website</a>
      </p>
    </div>
  </div>
  <script>
    const pwdInput = document.getElementById('password');
    const toggleBtn = document.getElementById('togglePwdBtn');
    if (pwdInput && toggleBtn) {
      toggleBtn.addEventListener('click', () => {
        const show = pwdInput.type === 'password';
        pwdInput.type = show ? 'text' : 'password';
        toggleBtn.textContent = show ? 'Sembunyi' : 'Lihat';
      });
    }
  </script>
</body>
</html>
