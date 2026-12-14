document.addEventListener('DOMContentLoaded', () => {
  const sidebar = document.getElementById('sidebar');
  const overlay = document.getElementById('sidebarOverlay');
  const toggle = document.getElementById('menuToggle');
  const closeMenu = () => { sidebar?.classList.remove('open'); overlay?.classList.remove('show'); };
  toggle?.addEventListener('click', () => { sidebar?.classList.toggle('open'); overlay?.classList.toggle('show'); });
  overlay?.addEventListener('click', closeMenu);
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenu(); });

  const search = document.getElementById('tableSearch');
  const table = document.getElementById('dataTable');
  search?.addEventListener('input', () => {
    const q = search.value.toLocaleLowerCase('id');
    table?.querySelectorAll('tbody tr').forEach(row => {
      row.hidden = !row.textContent.toLocaleLowerCase('id').includes(q);
    });
  });
});

// PWA "Sekolah Pintar": daftarkan service worker. Popup pasang aplikasi & izin ada di assets/js/pwa.js.
if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === 'localhost')) {
  window.addEventListener('load', () => { navigator.serviceWorker.register('sw.js').catch(() => {}); });
}

// Tombol mata pada setiap kolom sandi: tampilkan / sembunyikan isi password.
document.addEventListener('DOMContentLoaded', () => {
  const eye = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>';
  const eyeOff = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-7 0-11-7-11-7a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 7 11 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>';
  document.querySelectorAll('input[type="password"]').forEach(input => {
    if (input.closest('.pw-wrap')) return;
    const wrap = document.createElement('span');
    wrap.className = 'pw-wrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pw-toggle';
    btn.innerHTML = eye;
    btn.setAttribute('aria-label', 'Tampilkan sandi');
    btn.title = 'Tampilkan sandi';
    btn.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? eyeOff : eye;
      btn.setAttribute('aria-label', show ? 'Sembunyikan sandi' : 'Tampilkan sandi');
      btn.title = btn.getAttribute('aria-label');
      input.focus();
    });
    wrap.appendChild(btn);
    // Kembalikan ke mode tersembunyi sebelum formulir dikirim agar sandi tidak tersimpan sebagai teks biasa oleh browser.
    input.form?.addEventListener('submit', () => { input.type = 'password'; });
  });
});

// Tampilkan pesan hasil proses sebagai pop-up/toast untuk portal siswa.
document.addEventListener('DOMContentLoaded', () => {
  const toast = document.getElementById('studentToast');
  if (!toast) return;
  const alertBox = document.querySelector('.alert.success, .alert.danger, .alert.error');
  if (alertBox) {
    const isSuccess = alertBox.classList.contains('success');
    toast.classList.toggle('error', !isSuccess);
    const icon = toast.querySelector('.student-toast-icon');
    const message = toast.querySelector('.student-toast-message');
    if (icon) icon.innerHTML = isSuccess ? '<i class="fa-solid fa-circle-check"></i>' : '<i class="fa-solid fa-circle-exclamation"></i>';
    if (message) message.textContent = alertBox.textContent.trim();
    toast.classList.add('show');
    alertBox.style.display = 'none';
    window.setTimeout(() => toast.classList.remove('show'), 6500);
  }
});
