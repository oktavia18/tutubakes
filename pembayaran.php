<?php
/**
 * Halaman Pembayaran Transfer Bank Langsung ke M-Banking (Tanpa WhatsApp).
 * Alur ringkas 3 langkah:
 *   1. Salin nomor rekening & nominal tepat (termasuk kode unik)
 *   2. Buka aplikasi m-Banking dan transfer sesuai nominal tepat
 *   3. Upload foto bukti transfer & klik "Saya Sudah Transfer — Kirim Bukti"
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/config/db.php';

$orderCode = strtoupper(trim((string) ($_GET['code'] ?? $_POST['order_code'] ?? '')));
$phoneRaw  = trim((string) ($_GET['phone'] ?? $_POST['phone'] ?? ''));
$phoneNorm = normalize_wa_phone($phoneRaw);

$pdo = null;
$order = null;
$orderItems = [];
$uploadSuccess = null;
$uploadError = null;
$needsVerification = false;

try {
    $pdo = get_db();

    if ($orderCode !== '' && is_valid_wa_phone($phoneNorm)) {
        $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_code = :code LIMIT 1');
        $stmt->execute([':code' => $orderCode]);
        $found = $stmt->fetch() ?: null;

        // Wajib cocokkan kode pesanan DAN nomor WhatsApp pemesan untuk mencegah akses tidak sah (IDOR)
        if ($found && hash_equals((string) $found['customer_phone_norm'], $phoneNorm)) {
            $order = $found;
        }
    } elseif ($orderCode !== '' || $phoneRaw !== '') {
        $needsVerification = true;
    }

    // Handle Upload Bukti Transfer
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $order) {
        csrf_require();

        $rl = rate_limit_hit('payment_proof_upload', rate_limit_client_ip(), 10, 600);
        if (!$rl['allowed']) {
            $uploadError = 'Terlalu banyak percobaan unggah bukti transfer. Coba lagi dalam ' . $rl['retry_after'] . ' detik.';
        } else {
        $senderName = trim((string) ($_POST['sender_name'] ?? ''));
        if (mb_strlen($senderName) < 2 || mb_strlen($senderName) > 100) {
            $uploadError = 'Nama pengirim pada rekening wajib diisi (minimal 2 karakter).';
        } elseif (!isset($_FILES['payment_proof']) || !is_array($_FILES['payment_proof'])) {
            $uploadError = 'Silakan pilih foto bukti transfer terlebih dahulu.';
        } elseif (($order['payment_status'] ?? 'unpaid') === 'verified') {
            $uploadError = 'Pembayaran pesanan ini sudah terverifikasi oleh admin.';
        } else {
            $file = $_FILES['payment_proof'];
            $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($errCode === UPLOAD_ERR_NO_FILE) {
                $uploadError = 'Silakan unggah foto/screenshot bukti transfer m-Banking.';
            } elseif ($errCode !== UPLOAD_ERR_OK) {
                $uploadError = 'Gagal mengunggah file bukti transfer. Silakan coba lagi.';
            } elseif ((int) ($file['size'] ?? 0) > 4 * 1024 * 1024) {
                $uploadError = 'Ukuran foto bukti transfer maksimal 4 MB.';
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = (string) $finfo->file((string) $file['tmp_name']);
                $allowed = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp',
                ];

                if (!isset($allowed[$mime])) {
                    $uploadError = 'Format file harus berupa gambar JPG, PNG, atau WEBP.';
                } else {
                    $uploadDir = __DIR__ . '/uploads/payments';
                    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                        $uploadError = 'Folder penyimpanan bukti pembayaran tidak dapat dibuat.';
                    } else {
                        $safeCode = preg_replace('/[^A-Z0-9-]/', '', (string) $order['order_code']);
                        $fileName = 'proof-' . $safeCode . '-' . bin2hex(random_bytes(4)) . '.' . $allowed[$mime];
                        $destPath = $uploadDir . '/' . $fileName;
                        $relativePath = 'uploads/payments/' . $fileName;

                        if (!move_uploaded_file((string) $file['tmp_name'], $destPath)) {
                            $uploadError = 'Gagal menyimpan file bukti transfer ke server.';
                        } else {
                            $pdo->beginTransaction();
                            try {
                                $upd = $pdo->prepare(
                                    'UPDATE orders
                                     SET payment_proof = :proof,
                                         sender_name = :sender,
                                         payment_status = :pstatus,
                                         payment_submitted_at = NOW()
                                     WHERE id = :id'
                                );
                                $upd->execute([
                                    ':proof'   => $relativePath,
                                    ':sender'  => $senderName,
                                    ':pstatus' => 'pending_verification',
                                    ':id'      => (int) $order['id'],
                                ]);

                                create_admin_notification(
                                    $pdo,
                                    (int) $order['id'],
                                    'payment_proof_uploaded',
                                    'Bukti Transfer Masuk #' . $order['order_code'],
                                    sprintf(
                                        'Pengirim: %s — Cek nominal %s di m-banking.',
                                        $senderName,
                                        format_rupiah((int) $order['total_amount'])
                                    )
                                );

                                $pdo->commit();

                                // Segarkan data order terbaru
                                $refetch = $pdo->prepare('SELECT * FROM orders WHERE id = :id LIMIT 1');
                                $refetch->execute([':id' => (int) $order['id']]);
                                $order = $refetch->fetch() ?: $order;

                                $uploadSuccess = 'Bukti transfer berhasil dikirim! Notifikasi otomatis sudah diteruskan ke admin untuk dicek di m-banking.';
                            } catch (Throwable $txErr) {
                                if ($pdo->inTransaction()) {
                                    $pdo->rollBack();
                                }
                                @unlink($destPath);
                                $uploadError = 'Gagal memperbarui status pembayaran. Silakan coba lagi.';
                            }
                        }
                    }
                }
            }
        }
        }
    }

    if ($order) {
        $itemsStmt = $pdo->prepare('SELECT * FROM order_items WHERE order_id = :id ORDER BY id ASC');
        $itemsStmt->execute([':id' => (int) $order['id']]);
        $orderItems = $itemsStmt->fetchAll();
    }
} catch (Throwable $e) {
    $uploadError = 'Terjadi kendala saat mengakses database.';
}

$pageTitle = 'Pembayaran Transfer Bank — ' . APP_NAME;
$activeNav = 'order';

require_once __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
  <div class="container">
    <span class="eyebrow">Transfer m-Banking Langsung</span>
    <h1>Pembayaran Pesanan</h1>
    <p>Ikuti 3 langkah mudah di bawah ini untuk menyelesaikan pembayaran langsung ke rekening resmi <?= e(APP_NAME) ?>.</p>
  </div>
</section>

<section class="section">
  <div class="container">
    <?php if (!$order): ?>
      <div class="panel" style="max-width:560px;margin:0 auto;">
        <h2 class="panel-title"><?= $needsVerification ? 'Verifikasi Akses Pembayaran' : 'Pesanan Tidak Ditemukan' ?></h2>
        <p class="panel-subtitle">
          Demi keamanan data pesanan Anda, masukkan <strong>Kode Pesanan</strong> dan <strong>Nomor WhatsApp</strong> yang digunakan saat checkout.
        </p>
        <?php if ($orderCode !== '' && $phoneRaw !== ''): ?>
          <div class="alert alert-error mb-3" role="alert">
            Kombinasi kode pesanan dan nomor WhatsApp tidak cocok. Periksa kembali data Anda.
          </div>
        <?php endif; ?>
        <form method="get" action="<?= e(base_url('pembayaran.php')) ?>" class="form-stack">
          <div class="form-group">
            <label class="form-label" for="verifyCode">Kode Pesanan <span class="req">*</span></label>
            <input type="text" id="verifyCode" name="code" class="form-control" placeholder="Contoh: TB-20261227-XXXX" value="<?= e($orderCode) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="verifyPhone">Nomor WhatsApp <span class="req">*</span></label>
            <input type="tel" id="verifyPhone" name="phone" class="form-control" placeholder="Contoh: 081234567890" value="<?= e($phoneRaw) ?>" required>
          </div>
          <button type="submit" class="btn btn-primary btn-block">Buka Halaman Pembayaran</button>
        </form>
        <div class="mt-4" style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
          <a href="<?= e(base_url('saya.php')) ?>" class="btn btn-secondary btn-sm">Cek Pesanan Saya</a>
          <a href="<?= e(base_url('index.php')) ?>" class="btn btn-ghost btn-sm">Kembali ke Katalog</a>
        </div>
      </div>
    <?php else:
      $payMethodKey = (string) ($order['payment_method'] ?? 'transfer');
      $isEwallet = $payMethodKey === 'ewallet';
      $ewMeta = $isEwallet ? ewallet_meta($order['ewallet_provider'] ?? 'qris') : null;
      $bkMeta = (!$isEwallet && $payMethodKey === 'transfer') ? bank_meta($order['bank_provider'] ?? 'bca') : null;
      $payDisplayName = format_payment_label($payMethodKey, $order['ewallet_provider'] ?? null, $order['bank_provider'] ?? null);
      $payStatusKey = (string) ($order['payment_status'] ?? 'unpaid');
      $payStatusMeta = payment_status_meta($payStatusKey);
      $totalAmount = (int) $order['total_amount'];
      $uniqueCode = (int) ($order['unique_code'] ?? 0);
      $trackUrl = base_url('saya.php?phone=' . urlencode((string) $order['customer_phone_norm']) . '&code=' . urlencode((string) $order['order_code']));
      $canUpload = in_array($payStatusKey, ['unpaid', 'rejected'], true);
      $proofUrl = payment_proof_customer_url(
          $order['payment_proof'] ?? null,
          (string) $order['order_code'],
          (string) $order['customer_phone_norm']
      );
      $destBadgeMeta = $isEwallet ? $ewMeta : $bkMeta;
      $destLabel = $isEwallet ? ($ewMeta['label'] ?? 'E-Wallet') : ($bkMeta['label'] ?? BANK_NAME);
      $destAccount = $isEwallet ? ($ewMeta['account'] ?? '085157559061') : ($bkMeta['account'] ?? BANK_ACCOUNT_NUMBER);
      $destHolder = $isEwallet ? ($ewMeta['holder'] ?? BANK_ACCOUNT_NAME) : ($bkMeta['holder'] ?? BANK_ACCOUNT_NAME);
      $destCopyVal = preg_replace('/\s+/', '', $destAccount);
    ?>
      <?php if ($uploadSuccess !== null): ?>
        <div class="alert alert-success mb-4" role="status">
          <strong><?= e($uploadSuccess) ?></strong>
        </div>
      <?php endif; ?>
      <?php if ($uploadError !== null): ?>
        <div class="alert alert-error mb-4" role="alert"><?= e($uploadError) ?></div>
      <?php endif; ?>

      <!-- Panduan 3 Langkah Ringkas -->
      <div class="steps-grid mb-4">
        <div class="step-card">
          <span class="step-num">1</span>
          <h3>Salin <?= $isEwallet ? 'Tujuan' : 'Rekening' ?> &amp; Nominal Tepat</h3>
          <p>Gunakan tombol <strong>Salin</strong> pada <?= $isEwallet ? 'nomor/akun tujuan' : 'nomor rekening' ?> dan total transfer tepat<?= $uniqueCode > 0 ? ' (termasuk kode unik)' : '' ?>.</p>
        </div>
        <div class="step-card">
          <span class="step-num">2</span>
          <h3>Bayar via <?= $isEwallet ? e($ewMeta['label'] ?? 'E-Wallet') : 'Aplikasi m-Banking' ?></h3>
          <p>Buka aplikasi <strong><?= $isEwallet ? e($ewMeta['label'] ?? 'e-wallet pilihan Anda') : 'm-Banking Anda' ?></strong> dan bayar sesuai nominal tepat agar mudah diverifikasi admin.</p>
        </div>
        <div class="step-card">
          <span class="step-num">3</span>
          <h3>Upload Bukti &amp; Kirim</h3>
          <p>Unggah foto/screenshot bukti pembayaran lalu klik <strong>Saya Sudah Transfer — Kirim Bukti</strong> di halaman ini.</p>
        </div>
      </div>

      <div class="checkout-grid">
        <!-- Kolom Kiri: Rekening / E-Wallet Tujuan & Rincian Nominal -->
        <div class="panel">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:16px;">
            <div>
              <span class="text-sm text-muted">Kode Pesanan</span>
              <h2 class="history-code" style="font-size:1.35rem;margin-top:2px;"><?= e((string) $order['order_code']) ?></h2>
              <p class="text-sm text-muted mt-2"><?= e(format_datetime_id((string) $order['created_at'])) ?></p>
            </div>
            <span class="status-badge <?= e($payStatusMeta['badge']) ?>"><?= e($payStatusMeta['label']) ?></span>
          </div>

          <div class="bank-card">
            <div class="bank-card-header">
              <span class="bank-label"><?= $isEwallet ? 'Tujuan E-Wallet' : 'Rekening Tujuan Transfer' ?></span>
              <span style="display:inline-flex;align-items:center;gap:8px;">
                <?php if ($destBadgeMeta): ?>
                  <span class="ewallet-icon ewallet-icon-sm<?= !$isEwallet ? ' bank-badge-icon-sm' : '' ?>" style="background:<?= e($destBadgeMeta['bg']) ?>;color:<?= e($destBadgeMeta['fg']) ?>;"><?= e($destBadgeMeta['badge']) ?></span>
                <?php endif; ?>
                <strong class="bank-name"><?= e($destLabel) ?></strong>
              </span>
            </div>

            <div class="copy-row">
              <div>
                <small><?= $isEwallet ? 'Nomor / Akun Tujuan' : 'Nomor Rekening' ?></small>
                <div class="copy-value" id="copyBankNumber" style="font-size:<?= strlen($destAccount) > 18 ? '0.98rem' : '1.2rem' ?>;"><?= e($destAccount) ?></div>
              </div>
              <button type="button" class="btn btn-secondary btn-sm js-copy-btn" data-copy="<?= e($destCopyVal) ?>" data-label="<?= $isEwallet ? 'Akun tujuan' : 'Nomor rekening' ?>">
                Salin
              </button>
            </div>

            <div class="copy-row">
              <div>
                <small>Atas Nama</small>
                <div class="copy-value" style="font-family:var(--font-sans);font-size:1.05rem;"><?= e($destHolder) ?></div>
              </div>
            </div>

            <div class="copy-row copy-row-amount">
              <div>
                <small>Nominal Transfer Tepat</small>
                <div class="copy-value copy-value-amount" id="copyExactAmount"><?= e(format_rupiah($totalAmount)) ?></div>
              </div>
              <button type="button" class="btn btn-sage btn-sm js-copy-btn" data-copy="<?= $totalAmount ?>" data-label="Nominal tepat">
                Salin
              </button>
            </div>

            <?php if ($uniqueCode > 0): ?>
              <p class="bank-unique-tip">
                Transfer tepat hingga 3 digit terakhir (<strong><?= sprintf('%03d', $uniqueCode) ?></strong>) agar admin dapat mencocokkan dana masuk di m-banking lebih cepat.
              </p>
            <?php endif; ?>
          </div>

          <div class="summary-rows">
            <?php foreach ($orderItems as $it): ?>
              <div class="summary-row">
                <span><?= e((string) $it['product_name']) ?> &times; <?= (int) $it['quantity'] ?></span>
                <strong><?= e(format_rupiah((int) $it['line_total'])) ?></strong>
              </div>
            <?php endforeach; ?>
            <div class="summary-row">
              <span>Subtotal</span>
              <strong><?= e(format_rupiah((int) $order['subtotal'])) ?></strong>
            </div>
            <?php if ((int) $order['delivery_fee'] > 0): ?>
              <div class="summary-row">
                <span>Ongkir</span>
                <strong><?= e(format_rupiah((int) $order['delivery_fee'])) ?></strong>
              </div>
            <?php endif; ?>
            <?php if ($uniqueCode > 0): ?>
              <div class="summary-row">
                <span>Kode Unik Transfer</span>
                <strong>+ <?= e(format_rupiah($uniqueCode)) ?></strong>
              </div>
            <?php endif; ?>
            <div class="summary-row is-total">
              <span>Total Transfer</span>
              <span><?= e(format_rupiah($totalAmount)) ?></span>
            </div>
          </div>
        </div>

        <!-- Kolom Kanan: Upload Bukti Transfer atau Status Konfirmasi -->
        <div class="panel">
          <?php if ($payStatusKey === 'verified'): ?>
            <div class="order-success" style="padding:18px 8px;">
              <div class="success-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
              </div>
              <span class="eyebrow">Pembayaran Terverifikasi</span>
              <h2 class="panel-title mt-3">Terima Kasih, Pembayaran Diterima!</h2>
              <p class="panel-subtitle">Admin <?= e(APP_NAME) ?> telah memverifikasi dana transfer Anda. Pesanan segera diproses di dapur.</p>
              <?php if ($proofUrl): ?>
                <div class="proof-preview-box mb-4">
                  <img src="<?= e($proofUrl) ?>" alt="Bukti transfer terverifikasi">
                </div>
              <?php endif; ?>
              <a href="<?= e($trackUrl) ?>" class="btn btn-primary btn-lg">Pantau Status Pesanan</a>
            </div>
          <?php elseif ($payStatusKey === 'pending_verification'): ?>
            <div class="order-success" style="padding:18px 8px;">
              <div class="success-icon" style="background:#F8E8DA;color:#8A3F13;" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
              </div>
              <span class="eyebrow" style="background:#F8E8DA;color:#8A3F13;border-color:#EBD1BC;">Menunggu Verifikasi</span>
              <h2 class="panel-title mt-3">Bukti Transfer Sudah Terkirim!</h2>
              <p class="panel-subtitle">
                Notifikasi otomatis sudah diteruskan ke admin untuk dicek di m-banking.
                Status pesanan Anda akan berubah menjadi <strong>Terverifikasi</strong> segera setelah dana terkonfirmasi.
              </p>

              <div class="summary-rows" style="text-align:left;margin-bottom:16px;">
                <div class="summary-row"><span>Nama Pengirim</span><strong><?= e((string) ($order['sender_name'] ?: '-')) ?></strong></div>
                <div class="summary-row"><span>Nominal Dicek</span><strong><?= e(format_rupiah($totalAmount)) ?></strong></div>
                <?php if (!empty($order['payment_submitted_at'])): ?>
                  <div class="summary-row"><span>Waktu Upload</span><strong><?= e(format_datetime_id((string) $order['payment_submitted_at'])) ?></strong></div>
                <?php endif; ?>
              </div>

              <?php if ($proofUrl): ?>
                <div class="proof-preview-box mb-4">
                  <img src="<?= e($proofUrl) ?>" alt="Bukti transfer terkirim">
                </div>
              <?php endif; ?>

              <div class="order-success-actions">
                <a href="<?= e($trackUrl) ?>" class="btn btn-primary btn-lg">Cek Status di Halaman Saya</a>
                <a href="<?= e(base_url('index.php')) ?>" class="btn btn-secondary">Kembali ke Katalog</a>
              </div>
            </div>
          <?php else: ?>
            <h2 class="panel-title">Upload Bukti Transfer</h2>
            <p class="panel-subtitle">
              <?php if ($payStatusKey === 'rejected'): ?>
                Bukti sebelumnya ditolak oleh admin. Mohon pastikan nominal sesuai lalu unggah kembali bukti transfer yang jelas.
              <?php else: ?>
                Setelah transfer melalui m-Banking selesai, isi nama pengirim dan unggah foto bukti transfer Anda.
              <?php endif; ?>
            </p>

            <?php if ($payStatusKey === 'rejected'): ?>
              <div class="alert alert-error mb-3">
                <strong>Bukti transfer ditolak.</strong> Silakan unggah ulang bukti transfer yang valid dan terbaca jelas.
              </div>
            <?php endif; ?>

            <form method="post" action="<?= e(base_url('pembayaran.php?code=' . urlencode((string) $order['order_code']) . '&phone=' . urlencode((string) $order['customer_phone_norm']))) ?>" enctype="multipart/form-data" class="form-stack">
              <?= csrf_field() ?>
              <input type="hidden" name="order_code" value="<?= e((string) $order['order_code']) ?>">
              <input type="hidden" name="phone" value="<?= e((string) $order['customer_phone_norm']) ?>">

              <div class="form-group">
                <label class="form-label" for="senderName">Nama Pengirim di Rekening <span class="req">*</span></label>
                <input type="text" id="senderName" name="sender_name" class="form-control" placeholder="Contoh: Rina Sari" value="<?= e((string) ($order['sender_name'] ?: $order['customer_name'])) ?>" required maxlength="100">
                <span class="form-hint">Sesuai nama pemilik rekening m-banking pengirim.</span>
              </div>

              <div class="form-group">
                <label class="form-label" for="proofFile">Foto / Screenshot Bukti Transfer <span class="req">*</span></label>
                <input type="file" id="proofFile" name="payment_proof" class="form-control" accept="image/jpeg,image/png,image/webp" required>
                <span class="form-hint">Format JPG, PNG, atau WEBP (maksimal 4 MB).</span>
              </div>

              <div class="proof-preview-box is-hidden" id="clientProofPreviewWrap">
                <img id="clientProofPreview" alt="Preview bukti transfer">
              </div>

              <button type="submit" class="btn btn-primary btn-lg btn-block">
                Saya Sudah Transfer — Kirim Bukti
              </button>
              <a href="<?= e($trackUrl) ?>" class="btn btn-ghost btn-sm" style="align-self:center;">Bayar nanti · Cek status pesanan</a>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>
</section>

<script>
  (function () {
    'use strict';

    function fallbackCopy(text) {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      let ok = false;
      try {
        ok = document.execCommand('copy');
      } catch (_) {
        ok = false;
      }
      document.body.removeChild(ta);
      return ok;
    }

    async function copyText(text) {
      if (navigator.clipboard && window.isSecureContext) {
        try {
          await navigator.clipboard.writeText(text);
          return true;
        } catch (_) {
          return fallbackCopy(text);
        }
      }
      return fallbackCopy(text);
    }

    document.querySelectorAll('.js-copy-btn').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const value = btn.getAttribute('data-copy') || '';
        const label = btn.getAttribute('data-label') || 'Teks';
        const ok = await copyText(value);
        const orig = btn.textContent;
        if (ok) {
          btn.textContent = 'Tersalin!';
          btn.classList.add('is-copied');
          setTimeout(() => {
            btn.textContent = orig;
            btn.classList.remove('is-copied');
          }, 1800);
        } else {
          alert(label + ': ' + value);
        }
      });
    });

    const proofInput = document.getElementById('proofFile');
    const previewWrap = document.getElementById('clientProofPreviewWrap');
    const previewImg = document.getElementById('clientProofPreview');
    if (proofInput && previewWrap && previewImg) {
      proofInput.addEventListener('change', () => {
        const file = proofInput.files && proofInput.files[0];
        if (!file) {
          previewWrap.classList.add('is-hidden');
          return;
        }
        const reader = new FileReader();
        reader.onload = (ev) => {
          previewImg.src = String(ev.target.result || '');
          previewWrap.classList.remove('is-hidden');
        };
        reader.readAsDataURL(file);
      });
    }
  })();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
