/**
 * Sistem Notifikasi Real-Time Admin Tutu Bakes
 * - Polling api/admin_notifications.php setiap 6 detik saat tab aktif
 * - Berhenti sementara saat tab disembunyikan (document.hidden) & langsung cek saat aktif kembali
 * - Inisialisasi lastSeenId dari ID terbaru saat muatan pertama (tidak memicu suara/toast massal)
 * - Bunyi chime singkat via Web Audio API (tanpa file MP3 eksternal)
 * - Browser Desktop Notification (opsional, disimpan di localStorage)
 * - Dropdown lonceng, toast pojok kanan bawah, banner muat ulang tabel, modal preview bukti transfer
 */

(function () {
  'use strict';

  const CFG = window.ADMIN_NOTIF_CONFIG || {
    baseUrl: '/',
    csrfToken: '',
    initialLatestId: 0,
    initialUnread: 0,
    pageTitleBase: 'Dashboard Admin — Tutu Bakes',
  };

  const SOUND_KEY = 'tutubakes_admin_sound_enabled';
  const POLL_INTERVAL_MS = 6000;

  let lastSeenId = Number(CFG.initialLatestId || 0);
  let unreadCount = Number(CFG.initialUnread || 0);
  let initialized = lastSeenId >= 0 && typeof CFG.initialLatestId !== 'undefined';
  let pollTimer = null;
  let soundEnabled = false;
  let audioCtx = null;

  try {
    soundEnabled = localStorage.getItem(SOUND_KEY) === '1';
  } catch (_) {
    soundEnabled = false;
  }

  /* ---------- DOM References ---------- */
  const bellBtn = document.getElementById('notifBellBtn');
  const badgeEl = document.getElementById('notifBadge');
  const dropdownEl = document.getElementById('notifDropdown');
  const listEl = document.getElementById('notifList');
  const markAllBtn = document.getElementById('notifMarkAllBtn');
  const toggleBtn = document.getElementById('notifSoundToggle');
  const toastStack = document.getElementById('adminToastStack');
  const updateBanner = document.getElementById('orderUpdateBanner');
  const pendingVerifyEl = document.getElementById('pendingVerifyStat');

  // Proof Modal
  const modalBackdrop = document.getElementById('proofModalBackdrop');
  const modalCloseBtn = document.getElementById('proofModalClose');
  const modalTitle = document.getElementById('proofModalTitle');
  const modalCode = document.getElementById('proofModalCode');
  const modalSender = document.getElementById('proofModalSender');
  const modalAmount = document.getElementById('proofModalAmount');
  const modalStatus = document.getElementById('proofModalStatus');
  const modalImgWrap = document.getElementById('proofModalImgWrap');
  const modalImg = document.getElementById('proofModalImg');
  const modalNoImg = document.getElementById('proofModalNoImg');
  const modalVerifyForm = document.getElementById('proofVerifyForm');
  const modalVerifyId = document.getElementById('proofVerifyOrderId');
  const modalRejectForm = document.getElementById('proofRejectForm');
  const modalRejectId = document.getElementById('proofRejectOrderId');
  const modalActionsRow = document.getElementById('proofModalActions');

  function apiUrl(path) {
    return CFG.baseUrl.replace(/\/?$/, '/') + path.replace(/^\//, '');
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /* ---------- Web Audio Chime ---------- */
  function ensureAudioContext() {
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return null;
    if (!audioCtx) {
      audioCtx = new AudioCtx();
    }
    if (audioCtx.state === 'suspended') {
      audioCtx.resume().catch(() => {});
    }
    return audioCtx;
  }

  function playChime() {
    if (!soundEnabled) return;
    const ctx = ensureAudioContext();
    if (!ctx) return;
    try {
      const now = ctx.currentTime;
      // Dua nada hangat singkat (E5 -> A5)
      [
        { freq: 659.25, start: 0, dur: 0.16, gain: 0.12 },
        { freq: 880.0, start: 0.14, dur: 0.28, gain: 0.11 },
      ].forEach((n) => {
        const osc = ctx.createOscillator();
        const vol = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(n.freq, now + n.start);
        vol.gain.setValueAtTime(0.0001, now + n.start);
        vol.gain.exponentialRampToValueAtTime(n.gain, now + n.start + 0.02);
        vol.gain.exponentialRampToValueAtTime(0.0001, now + n.start + n.dur);
        osc.connect(vol);
        vol.connect(ctx.destination);
        osc.start(now + n.start);
        osc.stop(now + n.start + n.dur + 0.02);
      });
    } catch (_) {
      // Abaikan jika browser memblokir autoplay audio
    }
  }

  function syncToggleUI() {
    if (!toggleBtn) return;
    toggleBtn.classList.toggle('is-active', soundEnabled);
    toggleBtn.setAttribute('aria-pressed', String(soundEnabled));
    const txt = toggleBtn.querySelector('.notif-toggle-label');
    if (txt) {
      txt.textContent = soundEnabled ? 'Suara & Notifikasi Aktif' : 'Aktifkan Suara & Notifikasi';
    }
  }

  function syncBadgeAndTitle() {
    if (badgeEl) {
      badgeEl.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
      badgeEl.classList.toggle('is-hidden', unreadCount <= 0);
    }
    if (unreadCount > 0) {
      document.title = `(${unreadCount}) Notifikasi Baru — Admin Tutu Bakes`;
    } else {
      document.title = CFG.pageTitleBase;
    }
  }

  /* ---------- Proof Preview Modal ---------- */
  function openProofModal(info) {
    if (!modalBackdrop) return;
    modalTitle.textContent = info.type === 'payment_proof_uploaded'
      ? 'Verifikasi Bukti Transfer'
      : 'Detail Pembayaran Pesanan';
    modalCode.textContent = info.order_code || '-';
    modalSender.textContent = info.sender_name || info.customer_name || '-';
    modalAmount.textContent = info.formatted_total || '-';
    modalStatus.textContent = info.payment_status_label || 'Belum Bayar';
    modalStatus.className = 'status-badge ' + (info.payment_status_badge || 'status-pending');

    if (info.payment_proof_url) {
      modalImg.src = info.payment_proof_url;
      modalImgWrap.classList.remove('is-hidden');
      modalNoImg.classList.add('is-hidden');
    } else {
      modalImg.src = '';
      modalImgWrap.classList.add('is-hidden');
      modalNoImg.classList.remove('is-hidden');
    }

    const orderId = Number(info.order_id || 0);
    const showVerifyActions = orderId > 0 && info.payment_proof_url && info.payment_status !== 'verified';
    if (modalVerifyId) modalVerifyId.value = String(orderId);
    if (modalRejectId) modalRejectId.value = String(orderId);
    if (modalActionsRow) {
      modalActionsRow.classList.toggle('is-hidden', !showVerifyActions);
    }

    modalBackdrop.classList.add('is-open');
    modalBackdrop.setAttribute('aria-hidden', 'false');
  }

  function closeProofModal() {
    if (!modalBackdrop) return;
    modalBackdrop.classList.remove('is-open');
    modalBackdrop.setAttribute('aria-hidden', 'true');
  }

  // Expose helper agar tombol "Lihat Bukti" di tabel pesanan bisa memakai modal yang sama
  window.openAdminProofModal = openProofModal;

  /* ---------- Desktop Notification ---------- */
  function fireDesktopNotification(item) {
    if (!soundEnabled || !('Notification' in window) || Notification.permission !== 'granted') {
      return;
    }
    try {
      const notif = new Notification(item.title, {
        body: item.message,
        icon: apiUrl('assets/images/logo-tutu-bakes.png'),
        tag: 'tutubakes-notif-' + item.id,
      });
      notif.onclick = () => {
        window.focus();
        markAsRead(item.id);
        openProofModal(item);
        notif.close();
      };
    } catch (_) {}
  }

  /* ---------- Toast Pop-Up ---------- */
  function showNotifToast(item) {
    if (!toastStack) return;
    const isProof = item.type === 'payment_proof_uploaded';
    const el = document.createElement('div');
    el.className = 'admin-toast' + (isProof ? ' is-proof' : '');
    el.innerHTML = `
      <div class="admin-toast-body">
        <strong>${escapeHtml(item.title)}</strong>
        <p>${escapeHtml(item.message)}</p>
      </div>
      <div class="admin-toast-actions">
        <button type="button" class="btn btn-sage btn-sm js-toast-open">${isProof ? 'Lihat Bukti' : 'Lihat Pesanan'}</button>
        <button type="button" class="admin-toast-close" aria-label="Tutup">&times;</button>
      </div>
    `;
    toastStack.appendChild(el);
    requestAnimationFrame(() => el.classList.add('is-show'));

    const removeEl = () => {
      el.classList.remove('is-show');
      setTimeout(() => el.remove(), 260);
    };

    el.querySelector('.admin-toast-close').addEventListener('click', removeEl);
    el.querySelector('.js-toast-open').addEventListener('click', () => {
      markAsRead(item.id);
      if (isProof || item.payment_proof_url) {
        openProofModal(item);
      } else {
        window.location.href = apiUrl('admin/index.php?tab=orders');
      }
      removeEl();
    });

    setTimeout(removeEl, 10000);
  }

  /* ---------- Dropdown List Rendering ---------- */
  function renderDropdown(items) {
    if (!listEl) return;
    if (!Array.isArray(items) || items.length === 0) {
      listEl.innerHTML = `<div class="notif-empty">Belum ada notifikasi masuk.</div>`;
      return;
    }

    listEl.innerHTML = items.map((item) => {
      const isProof = item.type === 'payment_proof_uploaded';
      const unreadCls = Number(item.is_read) === 0 ? ' is-unread' : '';
      return `
        <button type="button" class="notif-item${unreadCls}" data-notif-idx="${items.indexOf(item)}">
          <span class="notif-item-dot ${isProof ? 'is-proof' : 'is-order'}" aria-hidden="true"></span>
          <span class="notif-item-content">
            <strong>${escapeHtml(item.title)}</strong>
            <span class="notif-item-msg">${escapeHtml(item.message)}</span>
            <small>${escapeHtml(item.created_at_label)}</small>
          </span>
        </button>
      `;
    }).join('');

    listEl.querySelectorAll('.notif-item').forEach((btn) => {
      btn.addEventListener('click', () => {
        const idx = Number(btn.getAttribute('data-notif-idx'));
        const item = items[idx];
        if (!item) return;
        markAsRead(item.id);
        closeDropdown();
        if (item.order_id && (item.type === 'payment_proof_uploaded' || item.payment_proof_url)) {
          openProofModal(item);
        } else if (item.order_id) {
          openProofModal(item);
        }
      });
    });
  }

  function closeDropdown() {
    if (!dropdownEl || !bellBtn) return;
    dropdownEl.classList.remove('is-open');
    bellBtn.setAttribute('aria-expanded', 'false');
  }

  /* ---------- API Calls ---------- */
  async function markAsRead(id) {
    try {
      const res = await fetch(apiUrl('api/admin_notifications.php'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CFG.csrfToken,
        },
        body: JSON.stringify({ action: 'mark_read', id: Number(id), csrf_token: CFG.csrfToken }),
      });
      const data = await res.json();
      if (data && data.ok) {
        unreadCount = Number(data.unread_count || 0);
        syncBadgeAndTitle();
        fetchNotifications(true);
      }
    } catch (_) {}
  }

  async function markAllRead() {
    try {
      const res = await fetch(apiUrl('api/admin_notifications.php'), {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CFG.csrfToken,
        },
        body: JSON.stringify({ action: 'mark_all_read', csrf_token: CFG.csrfToken }),
      });
      const data = await res.json();
      if (data && data.ok) {
        unreadCount = 0;
        syncBadgeAndTitle();
        fetchNotifications(true);
      }
    } catch (_) {}
  }

  async function fetchNotifications(silentRefresh = false) {
    try {
      const url = apiUrl(`api/admin_notifications.php?since_id=${initialized ? lastSeenId : -1}`);
      const res = await fetch(url, { cache: 'no-store' });
      if (res.status === 401) {
        stopPolling();
        return;
      }
      const data = await res.json();
      if (!data || !data.ok) return;

      unreadCount = Number(data.unread_count || 0);
      syncBadgeAndTitle();
      renderDropdown(data.notifications || []);

      if (pendingVerifyEl && typeof data.pending_verify_count !== 'undefined') {
        pendingVerifyEl.textContent = String(data.pending_verify_count);
      }

      if (!initialized) {
        lastSeenId = Number(data.latest_id || 0);
        initialized = true;
        return;
      }

      const incoming = Array.isArray(data.new_items) ? data.new_items : [];
      if (incoming.length > 0 && !silentRefresh) {
        const newestId = Math.max(lastSeenId, ...incoming.map((it) => Number(it.id || 0)));
        lastSeenId = newestId;

        incoming.forEach((item) => {
          showNotifToast(item);
          fireDesktopNotification(item);
        });
        playChime();

        if (updateBanner) {
          updateBanner.classList.remove('is-hidden');
        }
      } else if (Number(data.latest_id || 0) > lastSeenId) {
        lastSeenId = Number(data.latest_id || 0);
      }
    } catch (_) {
      // Abaikan gangguan jaringan sesaat
    }
  }

  function startPolling() {
    stopPolling();
    pollTimer = setInterval(() => {
      if (!document.hidden) {
        fetchNotifications(false);
      }
    }, POLL_INTERVAL_MS);
  }

  function stopPolling() {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  /* ---------- Event Binding ---------- */
  if (bellBtn && dropdownEl) {
    bellBtn.addEventListener('click', (e) => {
      e.stopPropagation();
      const open = dropdownEl.classList.toggle('is-open');
      bellBtn.setAttribute('aria-expanded', String(open));
      if (open) fetchNotifications(true);
    });
    document.addEventListener('click', (e) => {
      if (!dropdownEl.contains(e.target) && !bellBtn.contains(e.target)) {
        closeDropdown();
      }
    });
  }

  if (markAllBtn) {
    markAllBtn.addEventListener('click', markAllRead);
  }

  if (toggleBtn) {
    toggleBtn.addEventListener('click', async () => {
      soundEnabled = !soundEnabled;
      try {
        localStorage.setItem(SOUND_KEY, soundEnabled ? '1' : '0');
      } catch (_) {}
      syncToggleUI();

      if (soundEnabled) {
        ensureAudioContext();
        playChime();
        if ('Notification' in window && Notification.permission === 'default') {
          try {
            await Notification.requestPermission();
          } catch (_) {}
        }
      }
    });
  }

  if (modalCloseBtn) modalCloseBtn.addEventListener('click', closeProofModal);
  if (modalBackdrop) {
    modalBackdrop.addEventListener('click', (e) => {
      if (e.target === modalBackdrop) closeProofModal();
    });
  }
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') closeProofModal();
  });

  // Hubungkan tombol "Lihat Bukti" di tabel pesanan
  document.querySelectorAll('.js-open-proof').forEach((btn) => {
    btn.addEventListener('click', () => {
      try {
        const info = JSON.parse(btn.getAttribute('data-proof-json') || '{}');
        openProofModal(info);
      } catch (_) {}
    });
  });

  // Pause saat tab tersembunyi, cek langsung saat kembali aktif
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
      fetchNotifications(false);
    }
  });

  /* ---------- Init ---------- */
  syncToggleUI();
  syncBadgeAndTitle();
  fetchNotifications(true);
  startPolling();
})();
