<?php
/**
 * Halaman Riwayat & Cek Status Pesanan.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/helpers.php';

$pageTitle = 'Cek & Riwayat Pesanan — ' . APP_NAME;
$activeNav = 'track';

require_once __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
  <div class="container">
    <span class="eyebrow">Pelacakan Pesanan</span>
    <h1>Cek Status &amp; Riwayat Pesanan</h1>
    <p>Cukup masukkan nomor WhatsApp yang digunakan saat memesan untuk melihat status terbaru pesanan Anda dari dapur <?= e(APP_NAME) ?>.</p>
  </div>
</section>

<section class="section">
  <div class="container track-grid">
    <!-- Form Pelacakan -->
    <div>
      <div class="panel">
        <h2 class="panel-title">Lacak Pesanan</h2>
        <p class="panel-subtitle">Masukkan nomor WhatsApp Anda (contoh: <code>081234567890</code>).</p>

        <div class="alert alert-error mb-3 is-hidden" id="trackError" role="alert"></div>

        <form id="trackForm" class="form-stack">
          <div class="form-group">
            <label class="form-label" for="trackPhone">Nomor WhatsApp <span class="req">*</span></label>
            <input type="tel" id="trackPhone" class="form-control" placeholder="Contoh: 081234567890" required autocomplete="tel">
          </div>
          <div class="form-group">
            <label class="form-label" for="trackCode">Kode Pesanan <span class="text-muted" style="font-weight:400;">(opsional)</span></label>
            <input type="text" id="trackCode" class="form-control" placeholder="Contoh: TB-20261227-XXXX" autocomplete="off">
            <span class="form-hint">Isi kode pesanan untuk membuka detail alamat lengkap, link pembayaran, dan fitur Share Live Location.</span>
          </div>
          <button type="submit" class="btn btn-primary btn-block">Cek Status Pesanan</button>
        </form>
      </div>

      <div id="trackResult" class="is-hidden"></div>
    </div>

    <!-- Riwayat Lokal Perangkat -->
    <div class="panel">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:16px;">
        <div>
          <h2 class="panel-title">Riwayat di Perangkat Ini</h2>
          <p class="panel-subtitle" style="margin-bottom:0;">Klik tombol untuk menyegarkan status dari server.</p>
        </div>
        <button type="button" class="btn btn-ghost btn-sm is-hidden" id="clearHistoryBtn">Bersihkan</button>
      </div>

      <div class="history-list" id="orderHistoryList"></div>
    </div>
  </div>
</section>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin="" defer></script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
