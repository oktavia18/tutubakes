/**
 * Tutu Bakes — Vanilla JavaScript Interactivity
 * Mengelola keranjang localStorage, stepper jumlah, filter & pencarian katalog,
 * form checkout (fetch API orders.php), dan pelacakan pesanan (fetch API track.php).
 */

(function () {
  'use strict';

  const CONFIG = window.TUTUBAKES || {
    baseUrl: '/',
    waNumber: '',
    deliveryFee: 12000,
  };

  const CART_KEY = 'tutubakes_cart_v1';
  const HISTORY_KEY = 'tutubakes_order_history_v1';

  /* ---------- Utilities ---------- */
  function apiUrl(path) {
    return CONFIG.baseUrl.replace(/\/?$/, '/') + path.replace(/^\//, '');
  }

  function formatRupiah(amount) {
    const num = Math.max(0, Math.round(Number(amount) || 0));
    return 'Rp ' + num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function showToast(message, isError = false) {
    const container = document.getElementById('toastContainer');
    if (!container) return;
    const el = document.createElement('div');
    el.className = 'toast' + (isError ? ' is-error' : '');
    el.textContent = message;
    container.appendChild(el);
    requestAnimationFrame(() => el.classList.add('is-show'));
    setTimeout(() => {
      el.classList.remove('is-show');
      setTimeout(() => el.remove(), 260);
    }, 2800);
  }

  /* ---------- Cart Storage ---------- */
  function getCart() {
    try {
      const raw = localStorage.getItem(CART_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) {
      return [];
    }
  }

  function saveCart(cart) {
    try {
      localStorage.setItem(CART_KEY, JSON.stringify(cart));
    } catch (_) {
      showToast('Gagal menyimpan keranjang di browser.', true);
    }
    syncCartBadges(true);
    syncFloatingCartBar();
  }

  function getCartCount(cart = getCart()) {
    return cart.reduce((sum, item) => sum + (Number(item.qty) || 0), 0);
  }

  function getCartSubtotal(cart = getCart()) {
    return cart.reduce((sum, item) => sum + (Number(item.price) || 0) * (Number(item.qty) || 0), 0);
  }

  function getItemQty(productId) {
    const found = getCart().find((it) => Number(it.id) === Number(productId));
    return found ? Number(found.qty) : 0;
  }

  function addOrUpdateCartItem(product, nextQty) {
    const cart = getCart();
    const id = Number(product.id);
    const stock = Number(product.stock ?? 99);
    const idx = cart.findIndex((it) => Number(it.id) === id);

    if (nextQty <= 0) {
      if (idx !== -1) cart.splice(idx, 1);
      saveCart(cart);
      return 0;
    }

    const clamped = Math.min(nextQty, stock, 99);
    if (nextQty > stock) {
      showToast(`Stok "${product.name}" hanya tersisa ${stock}.`, true);
    }

    if (idx !== -1) {
      cart[idx].qty = clamped;
      cart[idx].price = Number(product.price);
      cart[idx].stock = stock;
      cart[idx].name = product.name;
      cart[idx].image_url = product.image_url;
    } else {
      cart.push({
        id,
        name: product.name,
        price: Number(product.price),
        stock,
        image_url: product.image_url,
        qty: clamped,
      });
    }

    saveCart(cart);
    return clamped;
  }

  function clearCart() {
    saveCart([]);
  }

  /* ---------- Order History Storage ---------- */
  function getOrderHistory() {
    try {
      const raw = localStorage.getItem(HISTORY_KEY);
      const parsed = raw ? JSON.parse(raw) : [];
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) {
      return [];
    }
  }

  function saveOrderToHistory(order) {
    const history = getOrderHistory().filter((it) => it.order_code !== order.order_code);
    history.unshift({
      order_code: order.order_code,
      customer_name: order.customer_name,
      customer_phone: order.customer_phone,
      total_amount: order.total_amount,
      formatted_total: order.formatted_total,
      status: order.status,
      status_label: order.status_label,
      created_at_label: order.created_at_label,
      items_count: Array.isArray(order.items)
        ? order.items.reduce((s, it) => s + Number(it.quantity || 0), 0)
        : 0,
    });
    try {
      localStorage.setItem(HISTORY_KEY, JSON.stringify(history.slice(0, 15)));
    } catch (_) {
      // Ignore storage quota issues
    }
  }

  /* ---------- Shared Navbar & Floating Bar ---------- */
  function syncCartBadges(animate = false) {
    const badge = document.getElementById('navCartCount');
    if (!badge) return;
    const count = getCartCount();
    badge.textContent = String(count);
    if (animate) {
      badge.classList.remove('is-bump');
      void badge.offsetWidth;
      badge.classList.add('is-bump');
    }
  }

  function syncFloatingCartBar() {
    const bar = document.getElementById('floatingCartBar');
    if (!bar) return;
    const cart = getCart();
    const count = getCartCount(cart);
    if (count > 0) {
      document.getElementById('floatingCartQty').textContent = `${count} item di keranjang`;
      document.getElementById('floatingCartTotal').textContent = formatRupiah(getCartSubtotal(cart));
      bar.classList.add('is-visible');
    } else {
      bar.classList.remove('is-visible');
    }
  }

  function initHeader() {
    const header = document.getElementById('siteHeader');
    const toggle = document.getElementById('navToggle');
    const nav = document.getElementById('mainNav');

    if (header) {
      window.addEventListener('scroll', () => {
        header.classList.toggle('is-scrolled', window.scrollY > 10);
      }, { passive: true });
    }

    if (toggle && nav) {
      toggle.addEventListener('click', () => {
        const open = nav.classList.toggle('is-open');
        toggle.setAttribute('aria-expanded', String(open));
      });
      nav.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => {
          nav.classList.remove('is-open');
          toggle.setAttribute('aria-expanded', 'false');
        });
      });
    }

    syncCartBadges(false);
    syncFloatingCartBar();
  }

  /* =================================================================
     PAGE: HOME / CATALOG (index.php)
     ================================================================= */
  function initCatalogPage() {
    const grid = document.getElementById('productGrid');
    if (!grid) return;

    const filterButtons = document.querySelectorAll('.filter-pill');
    const searchInput = document.getElementById('catalogSearch');
    const countLabel = document.getElementById('catalogCount');

    let activeCategory = 'all';
    let searchTerm = '';
    let searchTimer = null;
    const productCache = new Map();

    // Pre-hydrate cache from server-rendered cards if present
    grid.querySelectorAll('[data-product-json]').forEach((card) => {
      try {
        const p = JSON.parse(card.getAttribute('data-product-json') || '{}');
        if (p && p.id) productCache.set(Number(p.id), p);
      } catch (_) {}
    });

    function buildControlHtml(product) {
      const stock = Number(product.stock || 0);
      const qty = getItemQty(product.id);
      if (stock <= 0) {
        return `<button type="button" class="btn btn-secondary btn-sm" disabled>Habis</button>`;
      }
      if (qty > 0) {
        return `
          <div class="qty-stepper" data-stepper="${product.id}">
            <button type="button" class="qty-btn" data-action="dec" data-id="${product.id}" aria-label="Kurangi jumlah">&minus;</button>
            <span class="qty-value">${qty}</span>
            <button type="button" class="qty-btn" data-action="inc" data-id="${product.id}" aria-label="Tambah jumlah" ${qty >= stock ? 'disabled' : ''}>+</button>
          </div>
        `;
      }
      return `<button type="button" class="btn btn-primary btn-sm" data-action="add" data-id="${product.id}">+ Tambah ke Pesanan</button>`;
    }

    function renderProducts(products) {
      productCache.clear();
      products.forEach((p) => productCache.set(Number(p.id), p));

      if (countLabel) {
        countLabel.textContent = `Menampilkan ${products.length} menu pilihan`;
      }

      if (products.length === 0) {
        grid.innerHTML = `
          <div class="empty-state">
            <h3>Menu tidak ditemukan</h3>
            <p>Coba kata kunci lain atau tampilkan semua kategori kue kami.</p>
            <button type="button" class="btn btn-secondary btn-sm" id="resetFilterBtn">Tampilkan Semua Menu</button>
          </div>
        `;
        const resetBtn = document.getElementById('resetFilterBtn');
        if (resetBtn) {
          resetBtn.addEventListener('click', () => {
            activeCategory = 'all';
            searchTerm = '';
            if (searchInput) searchInput.value = '';
            filterButtons.forEach((b) => b.classList.toggle('is-active', b.dataset.category === 'all'));
            fetchProducts();
          });
        }
        return;
      }

      grid.innerHTML = products.map((p) => {
        const stock = Number(p.stock || 0);
        const isOut = stock <= 0;
        const badgeClass = p.badge && /baru|hemat/i.test(p.badge) ? 'product-badge is-sage' : 'product-badge';
        const stockClass = isOut ? 'stock-pill is-empty' : (stock <= 5 ? 'stock-pill is-low' : 'stock-pill');
        const stockText = isOut ? 'Habis' : `Stok ${stock}`;

        const detailUrl = apiUrl(`produk.php?slug=${encodeURIComponent(p.slug)}`);
        return `
          <article class="product-card${isOut ? ' is-out' : ''}" data-product-id="${p.id}">
            <a href="${escapeHtml(detailUrl)}" class="product-media" aria-label="Lihat detail ${escapeHtml(p.name)}">
              <img src="${escapeHtml(p.image_url)}" alt="${escapeHtml(p.name)}" loading="lazy" width="400" height="400">
              ${isOut
                ? `<span class="product-badge is-out">Habis</span>`
                : (p.badge ? `<span class="${badgeClass}">${escapeHtml(p.badge)}</span>` : '')}
              <span class="${stockClass}">${stockText}</span>
            </a>
            <div class="product-body">
              <span class="product-category">${escapeHtml(p.category_label)}</span>
              <h3 class="product-name"><a href="${escapeHtml(detailUrl)}">${escapeHtml(p.name)}</a></h3>
              ${p.serving_info ? `<span class="product-serving">${escapeHtml(p.serving_info)}</span>` : ''}
              <p class="product-desc">${escapeHtml(p.description)}</p>
              <div class="product-footer">
                <span class="product-price">${escapeHtml(p.formatted_price)}</span>
                <div class="product-action-slot" data-action-slot="${p.id}">
                  ${buildControlHtml(p)}
                </div>
              </div>
            </div>
          </article>
        `;
      }).join('');
    }

    async function fetchProducts() {
      const params = new URLSearchParams();
      if (activeCategory && activeCategory !== 'all') {
        params.set('category', activeCategory);
      }
      if (searchTerm.trim() !== '') {
        params.set('search', searchTerm.trim());
      }
      grid.style.opacity = '0.55';
      try {
        const res = await fetch(apiUrl('api/products.php') + (params.toString() ? '?' + params.toString() : ''));
        const data = await res.json();
        if (data && data.ok && Array.isArray(data.products)) {
          renderProducts(data.products);
        } else {
          showToast('Gagal memuat katalog menu.', true);
        }
      } catch (_) {
        showToast('Tidak dapat terhubung ke server.', true);
      } finally {
        grid.style.opacity = '1';
      }
    }

    // Event delegation for add/inc/dec buttons
    grid.addEventListener('click', (event) => {
      const btn = event.target.closest('button[data-action]');
      if (!btn) return;
      const id = Number(btn.dataset.id);
      const product = productCache.get(id);
      if (!product) return;

      const currentQty = getItemQty(id);
      const action = btn.dataset.action;

      if (action === 'add' || action === 'inc') {
        const next = addOrUpdateCartItem(product, currentQty + 1);
        if (action === 'add' && next > 0) {
          showToast(`${product.name} ditambahkan ke keranjang.`);
        }
      } else if (action === 'dec') {
        addOrUpdateCartItem(product, currentQty - 1);
      }

      const slot = grid.querySelector(`[data-action-slot="${id}"]`);
      if (slot) slot.innerHTML = buildControlHtml(product);
    });

    // Category filter click
    filterButtons.forEach((btn) => {
      btn.addEventListener('click', () => {
        activeCategory = btn.dataset.category || 'all';
        filterButtons.forEach((b) => b.classList.toggle('is-active', b === btn));
        fetchProducts();
      });
    });

    // Search debounce
    if (searchInput) {
      searchInput.addEventListener('input', () => {
        searchTerm = searchInput.value;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(fetchProducts, 260);
      });
    }

    // Sync initial button states with localStorage cart
    productCache.forEach((product, id) => {
      const slot = grid.querySelector(`[data-action-slot="${id}"]`);
      if (slot) slot.innerHTML = buildControlHtml(product);
    });
  }

  /* =================================================================
     PAGE: ORDER FORM (form-pesanan.php)
     ================================================================= */
  function initOrderPage() {
    const form = document.getElementById('orderForm');
    if (!form) return;

    const cartContainer = document.getElementById('cartItemsList');
    const summaryBox = document.getElementById('cartSummaryRows');
    const clearBtn = document.getElementById('clearCartBtn');
    const submitBtn = document.getElementById('submitOrderBtn');
    const errorBox = document.getElementById('orderErrorBox');
    const addressGroup = document.getElementById('deliveryAddressGroup');
    const addressInput = document.getElementById('deliveryAddress');
    const fulfillmentRadios = form.querySelectorAll('input[name="fulfillment_type"]');
    const paymentRadios = form.querySelectorAll('input[name="payment_method"]');
    const paymentNoteEl = document.getElementById('paymentMethodNote');
    const bankPanel = document.getElementById('bankPanel');
    const ewalletPanel = document.getElementById('ewalletPanel');
    const checkoutWrap = document.getElementById('checkoutLayout');
    const successWrap = document.getElementById('orderSuccessWrap');

    function getFulfillmentType() {
      const checked = form.querySelector('input[name="fulfillment_type"]:checked');
      return checked ? checked.value : 'pickup';
    }

    function getPaymentMethod() {
      const checked = form.querySelector('input[name="payment_method"]:checked');
      return checked ? checked.value : 'transfer';
    }

    function getBankProvider() {
      const checked = form.querySelector('input[name="bank_provider"]:checked');
      return checked ? checked.value : 'bca';
    }

    function getEwalletProvider() {
      const checked = form.querySelector('input[name="ewallet_provider"]:checked');
      return checked ? checked.value : 'qris';
    }

    function updatePaymentNote() {
      const method = getPaymentMethod();
      const checked = form.querySelector('input[name="payment_method"]:checked');
      if (paymentNoteEl && checked) {
        paymentNoteEl.textContent = checked.dataset.paymentNote || '';
      }
      if (bankPanel) {
        bankPanel.classList.toggle('is-hidden', method !== 'transfer');
      }
      if (ewalletPanel) {
        ewalletPanel.classList.toggle('is-hidden', method !== 'ewallet');
      }
      if (submitBtn && getCart().length > 0) {
        submitBtn.textContent = (method === 'transfer' || method === 'ewallet')
          ? 'Buat Pesanan & Lanjut Pembayaran'
          : 'Buat Pesanan Sekarang';
      }
    }

    function updateFulfillmentUI() {
      const isDelivery = getFulfillmentType() === 'delivery';
      if (addressGroup) addressGroup.classList.toggle('is-hidden', !isDelivery);
      if (addressInput) addressInput.required = isDelivery;
      if (isDelivery && checkoutMap) {
        setTimeout(() => checkoutMap.invalidateSize(), 120);
      }
      renderCart();
    }

    /* ---------- Checkout Share Live Location ---------- */
    const latInput = document.getElementById('deliveryLat');
    const lngInput = document.getElementById('deliveryLng');
    const liveActiveInput = document.getElementById('liveLocationActive');
    const btnShareLoc = document.getElementById('btnShareCurrentLoc');
    const btnToggleLive = document.getElementById('btnToggleLiveLoc');
    const btnClearLoc = document.getElementById('btnClearLoc');
    const locStatusEl = document.getElementById('checkoutLocStatus');
    const locMapEl = document.getElementById('checkoutLocMap');
    const locMetaEl = document.getElementById('checkoutLocMeta');
    const locCoordsEl = document.getElementById('checkoutLocCoords');
    const locMapsLink = document.getElementById('checkoutLocMapsLink');

    let checkoutMap = null;
    let checkoutMarker = null;
    let checkoutWatchId = null;

    function updateCheckoutLocUI(lat, lng, isLive) {
      if (latInput) latInput.value = Number(lat).toFixed(7);
      if (lngInput) lngInput.value = Number(lng).toFixed(7);
      if (liveActiveInput) liveActiveInput.value = isLive ? '1' : '0';

      if (locStatusEl) {
        locStatusEl.textContent = isLive ? 'Live Aktif' : 'Titik Dipilih';
        locStatusEl.className = 'loc-status-pill ' + (isLive ? 'is-live' : 'is-pinned');
      }
      if (locCoordsEl) {
        locCoordsEl.textContent = `Koordinat: ${Number(lat).toFixed(6)}, ${Number(lng).toFixed(6)}`;
      }
      if (locMapsLink) {
        locMapsLink.href = `https://www.google.com/maps?q=${Number(lat).toFixed(7)},${Number(lng).toFixed(7)}`;
      }
      if (locMetaEl) locMetaEl.classList.remove('is-hidden');
      if (btnClearLoc) btnClearLoc.classList.remove('is-hidden');

      if (locMapEl) {
        locMapEl.classList.remove('is-hidden');
        if (typeof window.L !== 'undefined') {
          if (!checkoutMap) {
            checkoutMap = window.L.map(locMapEl).setView([lat, lng], 16);
            window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
              attribution: '&copy; OpenStreetMap',
              maxZoom: 19,
            }).addTo(checkoutMap);
            checkoutMarker = window.L.marker([lat, lng], { draggable: true }).addTo(checkoutMap);
            checkoutMarker.on('dragend', () => {
              const pos = checkoutMarker.getLatLng();
              updateCheckoutLocUI(pos.lat, pos.lng, checkoutWatchId !== null);
            });
          } else {
            checkoutMap.setView([lat, lng], Math.max(checkoutMap.getZoom(), 15));
            checkoutMarker.setLatLng([lat, lng]);
          }
          setTimeout(() => checkoutMap.invalidateSize(), 100);
        }
      }
    }

    function stopCheckoutLive() {
      if (checkoutWatchId !== null && navigator.geolocation) {
        navigator.geolocation.clearWatch(checkoutWatchId);
      }
      checkoutWatchId = null;
      if (liveActiveInput) liveActiveInput.value = '0';
      if (btnToggleLive) {
        btnToggleLive.textContent = 'Aktifkan Live Location';
        btnToggleLive.classList.remove('is-live-on');
        btnToggleLive.setAttribute('aria-pressed', 'false');
      }
    }

    if (btnShareLoc) {
      btnShareLoc.addEventListener('click', () => {
        if (!navigator.geolocation) {
          showToast('Browser Anda tidak mendukung GPS / Geolocation.', true);
          return;
        }
        btnShareLoc.disabled = true;
        if (locStatusEl) locStatusEl.textContent = 'Mencari GPS...';
        navigator.geolocation.getCurrentPosition(
          (pos) => {
            btnShareLoc.disabled = false;
            updateCheckoutLocUI(pos.coords.latitude, pos.coords.longitude, checkoutWatchId !== null);
            showToast('Titik lokasi berhasil diambil! Geser pin jika perlu.');
          },
          (err) => {
            btnShareLoc.disabled = false;
            if (locStatusEl) locStatusEl.textContent = 'Gagal GPS';
            showToast(err.code === 1 ? 'Izin lokasi ditolak. Aktifkan izin lokasi di browser.' : 'Tidak dapat mendeteksi lokasi saat ini.', true);
          },
          { enableHighAccuracy: true, timeout: 12000, maximumAge: 10000 }
        );
      });
    }

    if (btnToggleLive) {
      btnToggleLive.addEventListener('click', () => {
        if (!navigator.geolocation) {
          showToast('Browser Anda tidak mendukung Live Location.', true);
          return;
        }
        if (checkoutWatchId !== null) {
          stopCheckoutLive();
          if (latInput.value && lngInput.value && locStatusEl) {
            locStatusEl.textContent = 'Titik Dipilih';
            locStatusEl.className = 'loc-status-pill is-pinned';
          }
          showToast('Live Location dihentikan.');
          return;
        }
        if (locStatusEl) locStatusEl.textContent = 'Menghubungkan Live...';
        btnToggleLive.textContent = 'Hentikan Live Location';
        btnToggleLive.classList.add('is-live-on');
        btnToggleLive.setAttribute('aria-pressed', 'true');
        checkoutWatchId = navigator.geolocation.watchPosition(
          (pos) => {
            updateCheckoutLocUI(pos.coords.latitude, pos.coords.longitude, true);
          },
          () => {
            stopCheckoutLive();
            showToast('Gagal mengaktifkan Live Location. Periksa izin lokasi browser.', true);
          },
          { enableHighAccuracy: true, timeout: 15000, maximumAge: 5000 }
        );
        showToast('Live Location aktif! Titik akan mengikuti lokasi Anda.');
      });
    }

    if (btnClearLoc) {
      btnClearLoc.addEventListener('click', () => {
        stopCheckoutLive();
        if (latInput) latInput.value = '';
        if (lngInput) lngInput.value = '';
        if (locStatusEl) {
          locStatusEl.textContent = 'Belum dipilih';
          locStatusEl.className = 'loc-status-pill';
        }
        if (locMapEl) locMapEl.classList.add('is-hidden');
        if (locMetaEl) locMetaEl.classList.add('is-hidden');
        btnClearLoc.classList.add('is-hidden');
      });
    }

    function renderCart() {
      const cart = getCart();
      const isDelivery = getFulfillmentType() === 'delivery';
      const subtotal = getCartSubtotal(cart);
      const deliveryFee = cart.length > 0 && isDelivery ? Number(CONFIG.deliveryFee) : 0;
      const total = subtotal + deliveryFee;

      if (clearBtn) clearBtn.classList.toggle('is-hidden', cart.length === 0);
      if (submitBtn) submitBtn.disabled = cart.length === 0;

      if (cart.length === 0) {
        cartContainer.innerHTML = `
          <div class="empty-state">
            <h3>Keranjang masih kosong</h3>
            <p>Pilih brownies, soft cookies, atau dessert favoritmu terlebih dahulu.</p>
            <a href="${escapeHtml(apiUrl('index.php#katalog'))}" class="btn btn-primary btn-sm">Lihat Katalog Menu</a>
          </div>
        `;
        summaryBox.innerHTML = '';
        return;
      }

      cartContainer.innerHTML = cart.map((item) => {
        const lineTotal = Number(item.price) * Number(item.qty);
        const maxStock = Number(item.stock || 99);
        return `
          <div class="cart-item" data-cart-id="${item.id}">
            <img src="${escapeHtml(item.image_url)}" alt="${escapeHtml(item.name)}" width="72" height="72">
            <div>
              <div class="cart-item-title">${escapeHtml(item.name)}</div>
              <div class="cart-item-price">${formatRupiah(item.price)} / item</div>
              <div class="cart-item-actions">
                <div class="qty-stepper">
                  <button type="button" class="qty-btn" data-cart-action="dec" data-id="${item.id}" aria-label="Kurangi jumlah">&minus;</button>
                  <span class="qty-value">${item.qty}</span>
                  <button type="button" class="qty-btn" data-cart-action="inc" data-id="${item.id}" aria-label="Tambah jumlah" ${item.qty >= maxStock ? 'disabled' : ''}>+</button>
                </div>
                <button type="button" class="cart-item-remove" data-cart-action="remove" data-id="${item.id}">Hapus</button>
              </div>
            </div>
            <div class="cart-item-total">${formatRupiah(lineTotal)}</div>
          </div>
        `;
      }).join('');

      summaryBox.innerHTML = `
        <div class="summary-row">
          <span>Subtotal (${getCartCount(cart)} item)</span>
          <strong>${formatRupiah(subtotal)}</strong>
        </div>
        <div class="summary-row">
          <span>${isDelivery ? 'Estimasi Ongkir' : 'Pengambilan (Pickup)'}</span>
          <strong>${isDelivery ? formatRupiah(deliveryFee) : 'Gratis'}</strong>
        </div>
        <div class="summary-row is-total">
          <span>Total Pembayaran</span>
          <span>${formatRupiah(total)}</span>
        </div>
      `;
    }

    cartContainer.addEventListener('click', (event) => {
      const btn = event.target.closest('button[data-cart-action]');
      if (!btn) return;
      const id = Number(btn.dataset.id);
      const cart = getCart();
      const item = cart.find((it) => Number(it.id) === id);
      if (!item) return;

      const action = btn.dataset.cartAction;
      if (action === 'inc') {
        addOrUpdateCartItem(item, Number(item.qty) + 1);
      } else if (action === 'dec') {
        addOrUpdateCartItem(item, Number(item.qty) - 1);
      } else if (action === 'remove') {
        addOrUpdateCartItem(item, 0);
        showToast(`${item.name} dihapus dari keranjang.`);
      }
      renderCart();
    });

    if (clearBtn) {
      clearBtn.addEventListener('click', () => {
        clearCart();
        renderCart();
        showToast('Keranjang dikosongkan.');
      });
    }

    fulfillmentRadios.forEach((radio) => radio.addEventListener('change', updateFulfillmentUI));
    paymentRadios.forEach((radio) => radio.addEventListener('change', updatePaymentNote));

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      errorBox.classList.add('is-hidden');
      errorBox.textContent = '';

      const cart = getCart();
      if (cart.length === 0) {
        errorBox.textContent = 'Keranjang pesanan masih kosong.';
        errorBox.classList.remove('is-hidden');
        return;
      }

      const payload = {
        customer_name: form.customer_name.value.trim(),
        customer_phone: form.customer_phone.value.trim(),
        fulfillment_type: getFulfillmentType(),
        payment_method: getPaymentMethod(),
        bank_provider: getPaymentMethod() === 'transfer' ? getBankProvider() : '',
        ewallet_provider: getPaymentMethod() === 'ewallet' ? getEwalletProvider() : '',
        delivery_address: form.delivery_address.value.trim(),
        delivery_lat: latInput ? latInput.value : '',
        delivery_lng: lngInput ? lngInput.value : '',
        live_location_active: liveActiveInput && liveActiveInput.value === '1' ? 1 : 0,
        pickup_datetime: form.pickup_datetime.value.trim(),
        notes: form.notes.value.trim(),
        items: cart.map((it) => ({
          product_id: Number(it.id),
          quantity: Number(it.qty),
        })),
      };

      submitBtn.disabled = true;
      submitBtn.textContent = 'Memproses pesanan...';

      try {
        const res = await fetch(apiUrl('api/orders.php'), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload),
        });
        const data = await res.json();

        if (!res.ok || !data.ok) {
          errorBox.textContent = data.message || 'Gagal memproses pesanan. Periksa data Anda.';
          errorBox.classList.remove('is-hidden');
          submitBtn.disabled = false;
          updatePaymentNote();
          return;
        }

        const order = data.order;
        saveOrderToHistory(order);
        clearCart();

        // Jika transfer bank atau e-wallet, langsung arahkan ke halaman pembayaran & upload bukti
        if ((order.payment_method === 'transfer' || order.payment_method === 'ewallet') && order.payment_url) {
          showToast('Pesanan tersimpan! Mengarahkan ke halaman pembayaran...');
          window.location.href = order.payment_url;
          return;
        }

        // Populate success card untuk Tunai / QRIS
        document.getElementById('successOrderCode').textContent = order.order_code;
        document.getElementById('successOrderTotal').textContent = order.formatted_total;
        const subtitleEl = document.getElementById('successSubtitle');
        if (subtitleEl) {
          subtitleEl.textContent = `Pesanan Anda sudah diteruskan otomatis ke admin. Pembayaran: ${order.payment_label} (${order.payment_desc}).`;
        }
        const summaryEl = document.getElementById('successOrderSummary');
        if (summaryEl) {
          summaryEl.innerHTML = `
            <div class="summary-row"><span>Pemesan</span><strong>${escapeHtml(order.customer_name)}</strong></div>
            <div class="summary-row"><span>Metode</span><strong>${escapeHtml(order.fulfillment_label)}</strong></div>
            <div class="summary-row"><span>Pembayaran</span><strong>${escapeHtml(order.payment_label)}</strong></div>
            <div class="summary-row is-total"><span>Total</span><span>${escapeHtml(order.formatted_total)}</span></div>
          `;
        }
        const payLink = document.getElementById('successPayLink');
        if (payLink) payLink.classList.add('is-hidden');
        document.getElementById('successTrackLink').href =
          apiUrl(`saya.php?phone=${encodeURIComponent(order.customer_phone)}&code=${encodeURIComponent(order.order_code)}`);

        checkoutWrap.classList.add('is-hidden');
        successWrap.classList.remove('is-hidden');
        window.scrollTo({ top: 0, behavior: 'smooth' });
        showToast('Pesanan berhasil disimpan!');
      } catch (_) {
        errorBox.textContent = 'Terjadi gangguan jaringan. Silakan coba lagi.';
        errorBox.classList.remove('is-hidden');
        submitBtn.disabled = false;
        updatePaymentNote();
      }
    });

    updateFulfillmentUI();
    updatePaymentNote();
    // Sinkronkan ulang jika user kembali memakai tombol Back (bfcache)
    window.addEventListener('pageshow', () => {
      updateFulfillmentUI();
      updatePaymentNote();
    });
  }

  /* =================================================================
     PAGE: TRACK & HISTORY (saya.php)
     ================================================================= */
  function initTrackPage() {
    const form = document.getElementById('trackForm');
    if (!form) return;

    const phoneInput = document.getElementById('trackPhone');
    const codeInput = document.getElementById('trackCode');
    const resultBox = document.getElementById('trackResult');
    const errorBox = document.getElementById('trackError');
    const historyWrap = document.getElementById('orderHistoryList');
    const clearHistoryBtn = document.getElementById('clearHistoryBtn');

    const TIMELINE_STEPS = [
      { key: 'pending', label: 'Menunggu' },
      { key: 'confirmed', label: 'Dikonfirmasi' },
      { key: 'baking', label: 'Dipanggang' },
      { key: 'ready', label: 'Siap' },
      { key: 'completed', label: 'Selesai' },
    ];

    function buildOrderCardHtml(order) {
      const currentIdx = TIMELINE_STEPS.findIndex((s) => s.key === order.status);
      const isCancelled = order.status === 'cancelled';

      const timelineHtml = isCancelled
        ? `<div class="alert alert-error mt-3">Pesanan ini telah <strong>dibatalkan</strong>. Hubungi kami via WhatsApp jika memerlukan bantuan.</div>`
        : `
          <div class="timeline" aria-label="Tahap status pesanan">
            ${TIMELINE_STEPS.map((step, idx) => {
              let cls = 'timeline-step';
              if (idx < currentIdx) cls += ' is-done';
              else if (idx === currentIdx) cls += ' is-current';
              const mark = idx < currentIdx ? '&#10003;' : (idx + 1);
              return `
                <div class="${cls}">
                  <span class="timeline-dot">${mark}</span>
                  <span class="timeline-label">${step.label}</span>
                </div>
              `;
            }).join('')}
          </div>
        `;

      const itemsHtml = (order.items || []).map((it) => `
        <div class="summary-row">
          <span>${escapeHtml(it.product_name)} &times; ${it.quantity}</span>
          <strong>${escapeHtml(it.formatted_total)}</strong>
        </div>
      `).join('');

      const isOnlinePay = order.payment_method === 'transfer' || order.payment_method === 'ewallet';
      const needsProof = isOnlinePay && (order.payment_status === 'unpaid' || order.payment_status === 'rejected');
      const payStatusBadge = order.payment_status_label
        ? `<span class="status-badge ${escapeHtml(order.payment_status_badge || 'status-pending')}">${escapeHtml(order.payment_status_label)}</span>`
        : '';

      const isDelivery = order.fulfillment_type === 'delivery';
      const isMasked = Boolean(order.details_masked);
      const hasLoc = Boolean(!isMasked && order.has_location && order.delivery_lat !== null && order.delivery_lng !== null);
      const isLive = Boolean(!isMasked && order.live_location_active);
      const privacyNoticeHtml = isMasked ? `
        <div class="alert alert-info mt-3">
          Demi privasi Anda, detail alamat lengkap, tautan pembayaran, dan kontrol Live Location disembunyikan. Masukkan <strong>Kode Pesanan</strong> lengkap pada form di atas untuk membukanya.
        </div>
      ` : '';
      const locCardHtml = (isDelivery && !isMasked) ? `
        <div class="live-loc-card mt-3" data-track-loc-box="${escapeHtml(order.order_code)}">
          <div class="live-loc-head">
            <div>
              <strong>Lokasi Pengiriman</strong>
              <p class="js-track-loc-updated">${hasLoc && order.location_updated_label ? 'Diperbarui: ' + escapeHtml(order.location_updated_label) : 'Bagikan titik GPS agar admin dapat memantau pengantaran.'}</p>
            </div>
            <span class="loc-status-pill ${hasLoc ? (isLive ? 'is-live' : 'is-pinned') : ''} js-track-loc-pill">
              ${hasLoc ? (isLive ? 'Live Aktif' : 'Titik Tersimpan') : 'Belum dibagikan'}
            </span>
          </div>
          <div class="live-loc-actions">
            <button type="button" class="btn btn-sage btn-sm js-track-live-btn"
              data-code="${escapeHtml(order.order_code)}"
              data-phone="${escapeHtml(order.customer_phone)}">
              ${isLive ? 'Perbarui / Hentikan Live' : 'Mulai Share Live Location'}
            </button>
            ${hasLoc && order.maps_url ? `<a href="${escapeHtml(order.maps_url)}" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm js-track-maps-link">Buka Google Maps &nearr;</a>` : ''}
          </div>
          <div class="live-loc-map ${hasLoc ? '' : 'is-hidden'} js-track-map"
            id="trackMap-${escapeHtml(order.order_code)}"
            data-lat="${hasLoc ? order.delivery_lat : ''}"
            data-lng="${hasLoc ? order.delivery_lng : ''}"></div>
        </div>
      ` : '';

      return `
        <div class="panel mt-4">
          <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
            <div>
              <span class="text-sm text-muted">Kode Pesanan</span>
              <h3 class="history-code" style="font-size:1.25rem;margin-top:2px;">${escapeHtml(order.order_code)}</h3>
              <p class="text-sm text-muted mt-2">${escapeHtml(order.created_at_label)}</p>
            </div>
            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;">
              <span class="status-badge ${escapeHtml(order.status_badge)}">${escapeHtml(order.status_label)}</span>
              ${isOnlinePay ? payStatusBadge : ''}
            </div>
          </div>

          <p class="mt-3 text-muted" style="font-size:14px;">${escapeHtml(order.status_desc)}</p>
          ${timelineHtml}

          <div class="summary-rows">
            <div class="summary-row"><span>Pemesan</span><strong>${escapeHtml(order.customer_name)}</strong></div>
            <div class="summary-row"><span>Metode</span><strong>${escapeHtml(order.fulfillment_label)}</strong></div>
            ${order.payment_label ? `<div class="summary-row"><span>Pembayaran</span><strong>${escapeHtml(order.payment_label)}</strong></div>` : ''}
            ${isOnlinePay && order.payment_status_label ? `<div class="summary-row"><span>Status Bayar</span><strong>${escapeHtml(order.payment_status_label)}</strong></div>` : ''}
            ${order.sender_name ? `<div class="summary-row"><span>Nama Pengirim</span><strong>${escapeHtml(order.sender_name)}</strong></div>` : ''}
            ${order.pickup_datetime ? `<div class="summary-row"><span>Jadwal</span><strong>${escapeHtml(order.pickup_datetime)}</strong></div>` : ''}
            ${order.delivery_address ? `<div class="summary-row"><span>Alamat</span><strong style="text-align:right;max-width:60%;">${escapeHtml(order.delivery_address)}</strong></div>` : ''}
          </div>

          <div class="summary-rows">
            ${itemsHtml}
            ${order.delivery_fee > 0 ? `<div class="summary-row"><span>Ongkir estimasi</span><strong>${escapeHtml(order.formatted_delivery)}</strong></div>` : ''}
            ${Number(order.unique_code || 0) > 0 ? `<div class="summary-row"><span>Kode unik transfer</span><strong>+ ${escapeHtml(order.formatted_unique)}</strong></div>` : ''}
            <div class="summary-row is-total">
              <span>Total</span>
              <span>${escapeHtml(order.formatted_total)}</span>
            </div>
          </div>

          ${privacyNoticeHtml}
          ${locCardHtml}

          ${isOnlinePay && order.payment_url ? `
            <div class="mt-4" style="display:flex;gap:10px;flex-wrap:wrap;">
              <a href="${escapeHtml(order.payment_url)}" class="btn ${needsProof ? 'btn-primary' : 'btn-secondary'} btn-sm">
                ${needsProof ? (order.payment_status === 'rejected' ? 'Upload Ulang Bukti Bayar' : 'Lihat Pembayaran & Upload Bukti') : 'Lihat Detail Pembayaran'}
              </a>
            </div>
          ` : ''}
        </div>
      `;
    }

    function renderOrderResults(orders) {
      const list = Array.isArray(orders) ? orders : [];
      const headerNote = list.length > 1
        ? `<p class="text-sm text-muted mt-4" style="margin-bottom:-6px;">Ditemukan <strong>${list.length}</strong> pesanan terbaru untuk nomor WhatsApp ini:</p>`
        : '';

      resultBox.innerHTML = headerNote + list.map(buildOrderCardHtml).join('');
      resultBox.classList.remove('is-hidden');

      // Inisialisasi peta Leaflet & tombol Live Location untuk setiap pesanan delivery
      const activeTrackWatches = window.__tbTrackWatches || (window.__tbTrackWatches = new Map());
      resultBox.querySelectorAll('[data-track-loc-box]').forEach((box) => {
        const mapEl = box.querySelector('.js-track-map');
        const liveBtn = box.querySelector('.js-track-live-btn');
        const pillEl = box.querySelector('.js-track-loc-pill');
        const updatedEl = box.querySelector('.js-track-loc-updated');
        let mapObj = null;
        let markerObj = null;

        function renderPin(lat, lng, isLiveNow, updatedLabel, mapsUrl) {
          if (pillEl) {
            pillEl.textContent = isLiveNow ? 'Live Aktif' : 'Titik Tersimpan';
            pillEl.className = 'loc-status-pill ' + (isLiveNow ? 'is-live' : 'is-pinned') + ' js-track-loc-pill';
          }
          if (updatedEl && updatedLabel) {
            updatedEl.textContent = 'Diperbarui: ' + updatedLabel;
          }
          let mapsA = box.querySelector('.js-track-maps-link');
          if (mapsUrl) {
            if (!mapsA) {
              mapsA = document.createElement('a');
              mapsA.className = 'btn btn-secondary btn-sm js-track-maps-link';
              mapsA.target = '_blank';
              mapsA.rel = 'noopener noreferrer';
              mapsA.textContent = 'Buka Google Maps ↗';
              box.querySelector('.live-loc-actions').appendChild(mapsA);
            }
            mapsA.href = mapsUrl;
          }
          if (mapEl) {
            mapEl.classList.remove('is-hidden');
            if (typeof window.L !== 'undefined') {
              if (!mapObj) {
                mapObj = window.L.map(mapEl).setView([lat, lng], 16);
                window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                  attribution: '&copy; OpenStreetMap',
                  maxZoom: 19,
                }).addTo(mapObj);
                markerObj = window.L.marker([lat, lng]).addTo(mapObj);
              } else {
                mapObj.setView([lat, lng], Math.max(mapObj.getZoom(), 15));
                markerObj.setLatLng([lat, lng]);
              }
              setTimeout(() => mapObj.invalidateSize(), 120);
            }
          }
        }

        if (mapEl && mapEl.dataset.lat && mapEl.dataset.lng) {
          renderPin(
            Number(mapEl.dataset.lat),
            Number(mapEl.dataset.lng),
            pillEl ? pillEl.classList.contains('is-live') : false,
            '',
            ''
          );
        }

        if (liveBtn) {
          const code = liveBtn.dataset.code;
          const phone = liveBtn.dataset.phone;
          liveBtn.addEventListener('click', () => {
            if (!navigator.geolocation) {
              showToast('Browser Anda tidak mendukung GPS / Live Location.', true);
              return;
            }
            if (activeTrackWatches.has(code)) {
              navigator.geolocation.clearWatch(activeTrackWatches.get(code));
              activeTrackWatches.delete(code);
              liveBtn.textContent = 'Mulai Share Live Location';
              liveBtn.classList.remove('is-live-on');
              fetch(apiUrl('api/location.php'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ order_code: code, phone, active: 0 }),
              }).then((r) => r.json()).then((d) => {
                if (d && d.ok && d.has_location) {
                  renderPin(d.delivery_lat, d.delivery_lng, false, d.location_updated_label, d.maps_url);
                }
              }).catch(() => {});
              showToast('Live Location dihentikan.');
              return;
            }

            let lastSentAt = 0;
            liveBtn.textContent = 'Hentikan Live Share';
            liveBtn.classList.add('is-live-on');
            const watchId = navigator.geolocation.watchPosition(
              async (pos) => {
                const now = Date.now();
                if (now - lastSentAt < 6000) return;
                lastSentAt = now;
                try {
                  const res = await fetch(apiUrl('api/location.php'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                      order_code: code,
                      phone,
                      lat: pos.coords.latitude,
                      lng: pos.coords.longitude,
                      active: 1,
                    }),
                  });
                  const d = await res.json();
                  if (d && d.ok) {
                    renderPin(d.delivery_lat, d.delivery_lng, true, d.location_updated_label, d.maps_url);
                  }
                } catch (_) {}
              },
              () => {
                liveBtn.textContent = 'Mulai Share Live Location';
                liveBtn.classList.remove('is-live-on');
                activeTrackWatches.delete(code);
                showToast('Gagal mengakses GPS. Pastikan izin lokasi diaktifkan.', true);
              },
              { enableHighAccuracy: true, timeout: 15000, maximumAge: 5000 }
            );
            activeTrackWatches.set(code, watchId);
            showToast('Live Location aktif! Admin sekarang bisa memantau lokasi Anda.');
          });
        }
      });

      // Update status in local history if present
      const hist = getOrderHistory();
      let changed = false;
      list.forEach((order) => {
        const idx = hist.findIndex((h) => h.order_code === order.order_code);
        if (idx !== -1) {
          hist[idx].status = order.status;
          hist[idx].status_label = order.status_label;
          changed = true;
        }
      });
      if (changed) {
        try {
          localStorage.setItem(HISTORY_KEY, JSON.stringify(hist));
        } catch (_) {}
        renderHistory();
      }
    }

    async function trackOrder(phone, orderCode = '') {
      errorBox.classList.add('is-hidden');
      resultBox.classList.add('is-hidden');

      const body = { phone };
      if (orderCode) body.order_code = orderCode;

      try {
        const res = await fetch(apiUrl('api/track.php'), {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(body),
        });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          errorBox.textContent = data.message || 'Pesanan tidak ditemukan.';
          errorBox.classList.remove('is-hidden');
          return;
        }
        const list = Array.isArray(data.orders) ? data.orders : (data.order ? [data.order] : []);
        renderOrderResults(list);
      } catch (_) {
        errorBox.textContent = 'Gagal terhubung ke server. Silakan coba lagi.';
        errorBox.classList.remove('is-hidden');
      }
    }

    function renderHistory() {
      const history = getOrderHistory();
      if (clearHistoryBtn) clearHistoryBtn.classList.toggle('is-hidden', history.length === 0);

      if (history.length === 0) {
        historyWrap.innerHTML = `
          <div class="empty-state" style="padding:36px 20px;">
            <h3>Belum ada riwayat</h3>
            <p>Pesanan yang dibuat melalui perangkat ini akan muncul di sini otomatis.</p>
            <a href="${escapeHtml(apiUrl('index.php#katalog'))}" class="btn btn-primary btn-sm">Mulai Pesan</a>
          </div>
        `;
        return;
      }

      historyWrap.innerHTML = history.map((it) => `
        <div class="history-card">
          <div class="history-card-top">
            <span class="history-code">${escapeHtml(it.order_code)}</span>
            <span class="status-badge status-${escapeHtml(it.status || 'pending')}">${escapeHtml(it.status_label || 'Menunggu')}</span>
          </div>
          <div class="history-meta">${escapeHtml(it.created_at_label || '')} &middot; ${it.items_count || 0} item &middot; <strong>${escapeHtml(it.formatted_total)}</strong></div>
          <div>
            <button type="button" class="btn btn-secondary btn-sm" data-track-code="${escapeHtml(it.order_code)}" data-track-phone="${escapeHtml(it.customer_phone)}">
              Cek Status Terbaru
            </button>
          </div>
        </div>
      `).join('');
    }

    historyWrap.addEventListener('click', (event) => {
      const btn = event.target.closest('button[data-track-code]');
      if (!btn) return;
      const code = btn.dataset.trackCode;
      const phone = btn.dataset.trackPhone;
      phoneInput.value = phone;
      if (codeInput) codeInput.value = code || '';
      trackOrder(phone, code);
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });

    if (clearHistoryBtn) {
      clearHistoryBtn.addEventListener('click', () => {
        localStorage.removeItem(HISTORY_KEY);
        renderHistory();
        showToast('Riwayat lokal dibersihkan.');
      });
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      trackOrder(phoneInput.value.trim(), codeInput ? codeInput.value.trim() : '');
    });

    renderHistory();

    // Auto-track if URL carries ?phone=... (code optional)
    const urlParams = new URLSearchParams(window.location.search);
    const paramPhone = urlParams.get('phone');
    const paramCode = urlParams.get('code') || '';
    if (paramPhone) {
      phoneInput.value = paramPhone;
      if (codeInput && paramCode) codeInput.value = paramCode;
      trackOrder(paramPhone, paramCode);
    }
  }

  /* =================================================================
     PAGE: PRODUCT DETAIL (produk.php)
     ================================================================= */
  function initDetailPage() {
    const root = document.getElementById('productDetailRoot');
    if (!root) return;

    const raw = root.getAttribute('data-detail-product');
    if (!raw) return;
    let product = null;
    try {
      product = JSON.parse(raw);
    } catch (_) {
      return;
    }
    if (!product || !product.id) return;

    const decBtn = document.getElementById('detailQtyDec');
    const incBtn = document.getElementById('detailQtyInc');
    const valEl = document.getElementById('detailQtyValue');
    const addBtn = document.getElementById('detailAddBtn');
    if (!decBtn || !incBtn || !valEl || !addBtn) return;

    const maxStock = Math.max(0, Number(product.stock || 0));
    let selectedQty = 1;

    function syncQtyUI() {
      valEl.textContent = String(selectedQty);
      decBtn.disabled = selectedQty <= 1;
      incBtn.disabled = selectedQty >= maxStock;
    }

    decBtn.addEventListener('click', () => {
      if (selectedQty > 1) {
        selectedQty -= 1;
        syncQtyUI();
      }
    });

    incBtn.addEventListener('click', () => {
      if (selectedQty < maxStock) {
        selectedQty += 1;
        syncQtyUI();
      }
    });

    addBtn.addEventListener('click', () => {
      const existing = getItemQty(product.id);
      const next = addOrUpdateCartItem(product, existing + selectedQty);
      if (next > existing) {
        showToast(`${product.name} (+${selectedQty}) masuk ke keranjang!`);
      }
    });

    syncQtyUI();
  }

  /* ---------- Bootstrap ---------- */
  document.addEventListener('DOMContentLoaded', () => {
    initHeader();
    initCatalogPage();
    initDetailPage();
    initOrderPage();
    initTrackPage();
  });
})();
