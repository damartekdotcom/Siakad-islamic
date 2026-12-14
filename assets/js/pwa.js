// PWA "Sekolah Pintar": popup pasang aplikasi di tengah layar HP (Android & iPhone) dan popup izin akses.
// Dimuat di halaman login, daftar, dan portal siswa.
(() => {
  const APP = 'Sekolah Pintar';
  const ICON = 'assets/icons/icon-192.png';
  const ua = navigator.userAgent || '';
  const isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const isAndroid = /android/i.test(ua);
  const isIOSSafari = isIOS && !/crios|fxios|edgios|opios|gsa\//i.test(ua);
  const isStandalone = () => window.matchMedia('(display-mode: standalone)').matches || window.matchMedia('(display-mode: fullscreen)').matches || navigator.standalone === true;
  const isMobile = isIOS || isAndroid || window.matchMedia('(pointer: coarse)').matches;
  const secure = window.isSecureContext;

  // Penyimpanan kecil per perangkat (bisa gagal di mode privat, jadi selalu dibungkus try/catch).
  const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  };
  const SNOOZE_KEY = 'sp-pwa-snooze';
  const PERM_KEY = 'sp-perm-done';
  const snoozed = () => Date.now() < Number(store.get(SNOOZE_KEY) || 0);
  const snooze = (hours) => store.set(SNOOZE_KEY, String(Date.now() + hours * 3600 * 1000));

  // Event pasang Android/Chrome bisa muncul sebelum skrip ini dimuat; ditangkap lebih awal di <head>.
  let deferred = window.__pwaPrompt || null;
  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferred = e;
    showInstallButtons();
    if (autoAllowed()) openInstall();
  });
  window.addEventListener('appinstalled', () => {
    deferred = null;
    window.__pwaPrompt = null;
    closeModal();
    hideInstallButtons();
    openPermissions();
  });

  /* ---------------- Ikon SVG (tanpa Font Awesome agar jalan di halaman login) ---------------- */
  const svg = {
    share: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="M8 7l4-4 4 4"/><path d="M5 11v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8"/></svg>',
    plus: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M12 8v8M8 12h8"/></svg>',
    dots: '<svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="19" r="2"/></svg>',
    pin: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/></svg>',
    cam: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 8a2 2 0 0 1 2-2h2l2-2h6l2 2h2a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="12" cy="13" r="4"/></svg>',
    bell: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>'
  };

  /* ---------------- Modal ---------------- */
  let modal = null;
  function closeModal() {
    if (!modal) return;
    modal.remove();
    modal = null;
    document.documentElement.classList.remove('pwa-lock');
  }
  function openModal(html, onReady) {
    closeModal();
    const el = document.createElement('div');
    el.className = 'pwa-modal';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.setAttribute('aria-labelledby', 'pwaTitle');
    el.innerHTML = '<div class="pwa-sheet"><button type="button" class="pwa-close" aria-label="Tutup" data-pwa-close>&times;</button>' + html + '</div>';
    document.body.appendChild(el);
    modal = el;
    document.documentElement.classList.add('pwa-lock');
    el.addEventListener('click', (e) => { if (e.target === el || e.target.closest('[data-pwa-close]')) { if (el.dataset.snooze) snooze(Number(el.dataset.snooze)); closeModal(); } });
    if (onReady) onReady(el);
    el.querySelector('.pwa-primary')?.focus();
    return el;
  }
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal) { if (modal.dataset.snooze) snooze(Number(modal.dataset.snooze)); closeModal(); } });
  const head = (title, text) => '<img class="pwa-logo" src="' + ICON + '" alt="Logo ' + APP + '"><h2 id="pwaTitle">' + title + '</h2><p class="pwa-text">' + text + '</p>';

  /* ---------------- Android / Chrome / Edge / Samsung ---------------- */
  function openInstall() {
    if (isStandalone()) return;
    if (isIOS) { openIOS(); return; }
    if (!deferred) { openManual(); return; }
    const el = openModal(
      head('Pasang aplikasi ' + APP, 'Buka portal siswa lebih cepat langsung dari layar utama HP, tampil penuh seperti aplikasi.') +
      '<ul class="pwa-points"><li>Tanpa unduh dari Play Store</li><li>Hemat kuota &amp; ruang penyimpanan</li><li>Satu ketuk untuk jadwal, presensi, dan materi</li></ul>' +
      '<button type="button" class="pwa-primary" data-pwa-go>Install sekarang</button><button type="button" class="pwa-secondary" data-pwa-close>Nanti saja</button>'
    );
    el.dataset.snooze = '24';
    el.querySelector('[data-pwa-go]').addEventListener('click', async () => {
      const p = deferred;
      if (!p) { openManual(); return; }
      deferred = null; window.__pwaPrompt = null;
      try {
        p.prompt();
        const choice = await p.userChoice;
        if (choice && choice.outcome === 'accepted') { hideInstallButtons(); openPermissions(); return; }
      } catch (err) {}
      snooze(24);
      closeModal();
    });
  }
  // Browser yang belum memberi event install (Samsung Internet, Firefox, Chrome yang belum siap).
  function openManual() {
    const el = openModal(
      head('Pasang aplikasi ' + APP, 'Tambahkan ' + APP + ' ke layar utama HP dengan langkah berikut:') +
      '<ol class="pwa-steps"><li><span class="pwa-step-icon">' + svg.dots + '</span><span>Ketuk tombol <b>menu ⋮</b> di pojok kanan atas browser.</span></li>' +
      '<li><span class="pwa-step-icon">' + svg.plus + '</span><span>Pilih <b>Install aplikasi</b> atau <b>Tambahkan ke layar utama</b>.</span></li>' +
      '<li><span class="pwa-step-icon"><img src="' + ICON + '" alt=""></span><span>Ketuk <b>Pasang / Tambah</b>, lalu buka ' + APP + ' dari layar utama.</span></li></ol>' +
      '<button type="button" class="pwa-primary" data-pwa-close>Mengerti</button>'
    );
    el.dataset.snooze = '24';
  }

  /* ---------------- iPhone / iPad (Safari tidak punya tombol install otomatis) ---------------- */
  function openIOS() {
    if (isStandalone()) return;
    const steps = isIOSSafari
      ? '<ol class="pwa-steps"><li><span class="pwa-step-icon">' + svg.share + '</span><span>Ketuk tombol <b>Bagikan</b> di bilah bawah Safari (kotak dengan panah ke atas).</span></li>' +
        '<li><span class="pwa-step-icon">' + svg.plus + '</span><span>Gulir ke bawah, pilih <b>Tambah ke Layar Utama</b> (Add to Home Screen).</span></li>' +
        '<li><span class="pwa-step-icon"><img src="' + ICON + '" alt=""></span><span>Ketuk <b>Tambah</b> di pojok kanan atas, lalu buka ' + APP + ' dari layar utama.</span></li></ol>'
      : '<ol class="pwa-steps"><li><span class="pwa-step-icon">' + svg.share + '</span><span>Ketuk tombol <b>Bagikan</b> di browser ini (di iOS 16.4+), atau buka halaman ini di <b>Safari</b>.</span></li>' +
        '<li><span class="pwa-step-icon">' + svg.plus + '</span><span>Pilih <b>Tambah ke Layar Utama</b>.</span></li>' +
        '<li><span class="pwa-step-icon"><img src="' + ICON + '" alt=""></span><span>Ketuk <b>Tambah</b>, lalu buka ' + APP + ' dari layar utama.</span></li></ol>';
    const el = openModal(
      head('Pasang ' + APP + ' di iPhone', 'iPhone memasang aplikasi web lewat menu Bagikan. Ikuti 3 langkah ini:') + steps +
      '<button type="button" class="pwa-primary" data-pwa-close>Mengerti</button>' +
      (isIOSSafari ? '<div class="pwa-ios-arrow" aria-hidden="true">' + svg.share + '<span>Tombol Bagikan ada di bawah</span></div>' : '')
    );
    el.dataset.snooze = '24';
  }

  /* ---------------- Izin akses: lokasi, kamera, notifikasi ---------------- */
  const perms = [
    { key: 'geolocation', icon: svg.pin, title: 'Lokasi (GPS)', desc: 'Untuk presensi sesuai radius sekolah.' },
    { key: 'camera', icon: svg.cam, title: 'Kamera', desc: 'Untuk foto selfie saat presensi masuk & pulang.' },
    { key: 'notifications', icon: svg.bell, title: 'Notifikasi', desc: 'Untuk info sekolah, tugas, dan ujian.' }
  ];
  const supported = {
    geolocation: () => 'geolocation' in navigator,
    camera: () => !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),
    notifications: () => 'Notification' in window
  };
  async function stateOf(key) {
    if (!supported[key]()) return 'unsupported';
    if (key === 'notifications') return Notification.permission === 'default' ? 'prompt' : Notification.permission;
    try { const r = await navigator.permissions.query({ name: key }); return r.state; } catch (e) { return 'prompt'; }
  }
  function request(key) {
    if (key === 'notifications') {
      // Harus dipanggil langsung dari ketukan pengguna (wajib di iPhone).
      try {
        const r = Notification.requestPermission();
        return (r && r.then ? r : Promise.resolve(Notification.permission)).then(s => s === 'default' ? 'prompt' : s).catch(() => 'denied');
      } catch (e) { return Promise.resolve('denied'); }
    }
    if (key === 'geolocation') {
      return new Promise(resolve => navigator.geolocation.getCurrentPosition(() => resolve('granted'), (err) => resolve(err && err.code === 1 ? 'denied' : 'granted'), { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 }));
    }
    return navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false })
      .then(stream => { stream.getTracks().forEach(t => t.stop()); return 'granted'; })
      .catch(err => (err && (err.name === 'NotAllowedError' || err.name === 'SecurityError')) ? 'denied' : 'unsupported');
  }
  const label = { granted: 'Diizinkan', denied: 'Ditolak', prompt: 'Belum', unsupported: 'Tidak tersedia' };
  async function openPermissions(force) {
    if (!secure) return;
    const states = {};
    for (const p of perms) states[p.key] = await stateOf(p.key);
    const pending = perms.filter(p => states[p.key] === 'prompt');
    if (!force && !pending.length) { store.set(PERM_KEY, '1'); return; }
    const rows = perms.map(p => '<li data-perm="' + p.key + '"><span class="pwa-step-icon">' + p.icon + '</span><span><b>' + p.title + '</b><small>' + p.desc + '</small></span><em class="pwa-badge s-' + states[p.key] + '">' + label[states[p.key]] + '</em></li>').join('');
    const el = openModal(
      head('Izinkan akses aplikasi', APP + ' memerlukan izin berikut agar semua fitur berjalan. Ketuk tombol di bawah lalu pilih <b>Izinkan</b> pada setiap pertanyaan.') +
      '<ul class="pwa-perms">' + rows + '</ul>' +
      '<button type="button" class="pwa-primary" data-pwa-allow>Izinkan semua</button><button type="button" class="pwa-secondary" data-pwa-close>Lewati</button>' +
      '<p class="pwa-note" hidden data-pwa-denied>Izin yang ditolak bisa diaktifkan lagi lewat <b>Pengaturan HP → Aplikasi/Situs → ' + APP + '</b> (iPhone: <b>Pengaturan → Safari / ' + APP + '</b>).</p>'
    );
    store.set(PERM_KEY, '1'); // tampil otomatis sekali; berikutnya lewat tombol "Izin akses aplikasi"
    if (Object.values(states).includes('denied')) el.querySelector('[data-pwa-denied]').hidden = false;
    const btn = el.querySelector('[data-pwa-allow]');
    const set = (key, s) => {
      const b = el.querySelector('[data-perm="' + key + '"] .pwa-badge');
      if (b) { b.className = 'pwa-badge s-' + s; b.textContent = label[s]; }
      if (s === 'denied') el.querySelector('[data-pwa-denied]').hidden = false;
    };
    btn.addEventListener('click', async (ev) => {
      ev.stopPropagation(); // jangan sampai klik ini ikut dianggap "tutup" setelah tombol berubah jadi "Selesai"
      btn.disabled = true;
      btn.textContent = 'Meminta izin...';
      // Notifikasi diminta pertama kali karena wajib dalam ketukan pengguna.
      const order = ['notifications', 'geolocation', 'camera'];
      for (const key of order) {
        if (states[key] !== 'prompt') continue;
        const s = await request(key);
        states[key] = s; set(key, s);
      }
      store.set(PERM_KEY, '1');
      btn.disabled = false;
      btn.textContent = 'Selesai';
      btn.removeAttribute('data-pwa-allow');
      btn.setAttribute('data-pwa-close', '');
    }, { once: true });
  }

  /* ---------------- Tombol "Pasang aplikasi" di halaman ---------------- */
  function showInstallButtons() { if (!isStandalone()) document.querySelectorAll('[data-pwa-install]').forEach(b => b.classList.add('show')); }
  function hideInstallButtons() { document.querySelectorAll('[data-pwa-install]').forEach(b => b.classList.remove('show')); }
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-pwa-install]')) { e.preventDefault(); openInstall(); }
    if (e.target.closest('[data-pwa-permissions]')) { e.preventDefault(); openPermissions(true); }
  });

  /* ---------------- Kapan popup muncul otomatis ---------------- */
  function autoAllowed() { return isMobile && !isStandalone() && !snoozed() && !modal; }
  function start() {
    if (isStandalone()) {
      hideInstallButtons();
      document.querySelectorAll('[data-pwa-permissions]').forEach(b => b.classList.add('show'));
      // Di aplikasi terpasang: minta izin sekali (iPhone memisahkan izin aplikasi layar utama dari Safari).
      if (!store.get(PERM_KEY)) setTimeout(() => openPermissions(), 900);
      return;
    }
    if (isIOS || isAndroid || deferred) showInstallButtons();
    if (!autoAllowed()) return;
    if (isIOS) { setTimeout(() => { if (autoAllowed()) openIOS(); }, 1200); return; }
    if (deferred) { setTimeout(() => { if (autoAllowed()) openInstall(); }, 800); return; }
    // Android tanpa event install dalam beberapa detik: tampilkan panduan manual.
    if (isAndroid) setTimeout(() => { if (autoAllowed() && !deferred) openManual(); }, 4000);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
