// Mutabaah yaumiyah: simpan otomatis, penghitung, waktu shalat, dan formulir hafalan.
(() => {
  const root = document.getElementById('ib');
  if (!root) return;
  const date = root.dataset.date;
  const csrf = root.dataset.csrf;
  const pending = {};

  function toast(message, ok = false) {
    const t = document.getElementById('studentToast');
    if (!t) { if (!ok) alert(message); return; }
    t.classList.toggle('error', !ok);
    t.querySelector('.student-toast-icon').innerHTML = ok ? '<i class="fa-solid fa-circle-check"></i>' : '<i class="fa-solid fa-circle-exclamation"></i>';
    t.querySelector('.student-toast-message').textContent = message;
    t.style.setProperty('display', 'flex', 'important');
    t.classList.add('show');
    clearTimeout(window.ibToastTimer);
    window.ibToastTimer = setTimeout(() => { t.classList.remove('show'); t.style.removeProperty('display'); }, 3500);
  }

  async function save(params) {
    const body = new URLSearchParams({ ajax: '1', _csrf: csrf, date, ...params });
    try {
      const res = await fetch('ibadah.php?d=' + encodeURIComponent(date), { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
      const data = await res.json().catch(() => ({ ok: false, error: 'Respons server tidak valid.' }));
      if (!data.ok) { toast(data.error || 'Gagal menyimpan.'); return null; }
      if (data.day) render(data);
      return data;
    } catch (e) { toast('Tidak tersambung ke server. Periksa internet.'); return null; }
  }

  // Tampilkan nilai terbaru dari server di semua elemen yang terkait.
  function render(data) {
    const d = data.day;
    root.querySelectorAll('[data-value]').forEach(el => { const k = el.dataset.value; if (k in d && !pending[k]) el.textContent = d[k]; });
    root.querySelectorAll('[data-toggle]').forEach(el => el.classList.toggle('on', !!Number(d[el.dataset.toggle])));
    const tiles = { shalat_done: data.shalat_done + '/5', rawatib_done: data.rawatib_done + '/8', dhuha: d.dhuha, tahajud: d.tahajud, tilawah_pages: d.tilawah_pages, dzikir_count: d.dzikir_count + 'x', sedekah: d.sedekah + 'x', shalawat: d.shalawat + 'x' };
    root.querySelectorAll('[data-tile]').forEach(el => { if (el.dataset.tile in tiles) el.textContent = tiles[el.dataset.tile]; });
    root.querySelectorAll('[data-prayer]').forEach(row => {
      const p = (d.shalat || {})[row.dataset.prayer] || {};
      row.classList.toggle('done', !!p.done);
      row.querySelectorAll('[data-method]').forEach(b => b.classList.toggle('on', p.method === b.dataset.method));
      row.querySelectorAll('[data-flag]').forEach(b => b.classList.toggle('on', !!p[b.dataset.flag]));
    });
    root.querySelectorAll('[data-item]').forEach(el => el.classList.toggle('on', (d.amalan_lain || []).includes(Number(el.dataset.item))));
    const cell = root.querySelector('.ib-week [data-week="' + date + '"]');
    if (cell && weekMetric) {
      const v = weekMetric(d);
      cell.textContent = v === true ? '✓' : (v ? v : '—');
      cell.classList.toggle('on', !!v);
    }
  }
  const tab = new URLSearchParams(location.search).get('tab') || 'sunnah';
  const metrics = { sunnah: d => d.dhuha + d.tahajud + d.witir, puasa: d => !!Number(d.puasa), tilawah: d => d.tilawah_pages, dzikir: d => d.dzikir_count, sedekah: d => d.sedekah, shalawat: d => d.shalawat, kajian: d => d.kajian_online + d.kajian_offline, lain: d => (d.amalan_lain || []).length };
  const weekMetric = new URLSearchParams(location.search).get('v') === 'ibadah' ? metrics[tab] : null;

  // Penghitung +/-
  root.querySelectorAll('.ib-stepper').forEach(box => box.addEventListener('click', e => {
    const b = e.target.closest('button[data-delta]');
    if (b) save({ act: 'inc', field: box.dataset.field, value: b.dataset.delta });
  }));
  // Kartu ketuk (puasa, dzikir pagi/petang)
  root.querySelectorAll('[data-toggle]').forEach(card => {
    const go = () => save({ act: 'set', field: card.dataset.toggle, value: card.classList.contains('on') ? '0' : '1' });
    card.addEventListener('click', go);
    card.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
  });
  root.querySelectorAll('select[data-text]').forEach(sel => sel.addEventListener('change', () => save({ act: 'set', field: sel.dataset.text, value: sel.value })));
  root.querySelectorAll('[data-save-text]').forEach(b => b.addEventListener('click', async () => {
    const input = root.querySelector('[data-text-input="' + b.dataset.saveText + '"]');
    if (await save({ act: 'set', field: b.dataset.saveText, value: input.value })) toast('Posisi tilawah tersimpan.', true);
  }));

  // Tasbih/shalawat: ketukan dikumpulkan lalu dikirim sekaligus agar ringan.
  let timer = null;
  root.querySelectorAll('[data-orb]').forEach(orb => orb.addEventListener('click', () => {
    const f = orb.dataset.orb;
    const v = orb.querySelector('[data-value]');
    v.textContent = Number(v.textContent) + 1;
    orb.classList.remove('pulse'); void orb.offsetWidth; orb.classList.add('pulse');
    if (navigator.vibrate) navigator.vibrate(15);
    pending[f] = (pending[f] || 0) + 1;
    clearTimeout(timer);
    timer = setTimeout(flush, 700);
  }));
  function flush() { for (const f of Object.keys(pending)) { const n = pending[f]; delete pending[f]; if (n) save({ act: 'inc', field: f, value: n }); } }
  window.addEventListener('pagehide', () => {
    for (const f of Object.keys(pending)) navigator.sendBeacon('ibadah.php?d=' + encodeURIComponent(date), new URLSearchParams({ ajax: '1', _csrf: csrf, date, act: 'inc', field: f, value: pending[f] }));
  });
  root.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => save({ act: 'inc', field: b.dataset.add, value: b.dataset.amount })));
  root.querySelectorAll('[data-add-custom]').forEach(b => b.addEventListener('click', () => {
    const input = root.querySelector('[data-custom="' + b.dataset.addCustom + '"]');
    const n = parseInt(input.value, 10);
    if (!(n > 0)) { toast('Isi jumlah terlebih dahulu.'); return; }
    save({ act: 'inc', field: b.dataset.addCustom, value: n }); input.value = '';
  }));
  root.querySelectorAll('[data-reset]').forEach(b => b.addEventListener('click', () => {
    if (confirm('Reset hitungan hari ini menjadi 0?')) save({ act: 'set', field: b.dataset.reset, value: 0 });
  }));

  // Shalat wajib
  root.querySelectorAll('[data-prayer]').forEach(row => {
    const p = row.dataset.prayer;
    row.querySelector('.ib-expand').addEventListener('click', () => row.classList.toggle('open'));
    row.querySelector('.ib-sh-name').addEventListener('click', () => row.classList.toggle('open'));
    row.querySelector('.ib-sh-check').addEventListener('click', () => save({ act: 'shalat', prayer: p, field: 'done', value: row.classList.contains('done') ? '0' : '1' }));
    row.querySelectorAll('[data-method]').forEach(b => b.addEventListener('click', () => save({ act: 'shalat', prayer: p, field: 'method', value: b.dataset.method })));
    row.querySelectorAll('[data-flag]').forEach(b => b.addEventListener('click', () => save({ act: 'shalat', prayer: p, field: b.dataset.flag, value: b.classList.contains('on') ? '0' : '1' })));
  });

  // Amalan lain
  root.querySelectorAll('[data-amalan]').forEach(b => b.addEventListener('click', () => save({ act: 'amalan_toggle', value: b.dataset.amalan })));
  root.querySelectorAll('[data-remove]').forEach(b => b.addEventListener('click', async () => {
    if (!confirm('Hapus amalan ini dari daftar?')) return;
    if (await save({ act: 'amalan_remove', value: b.dataset.remove })) b.closest('[data-item]').remove();
  }));
  const addBtn = document.getElementById('ibCustomAdd');
  addBtn?.addEventListener('click', async () => {
    const input = document.getElementById('ibCustomName');
    if (!input.value.trim()) { toast('Isi nama amalan.'); return; }
    if (await save({ act: 'amalan_add', value: input.value.trim() })) location.reload();
  });

  // Gulir tab aktif agar terlihat.
  root.querySelector('.ib-tabs a.on')?.scrollIntoView({ inline: 'center', block: 'nearest' });

  // ---------- Tanggal hijriah & waktu shalat (metode Kemenag: Subuh 20°, Isya 18°, ihtiyat 2 menit) ----------
  const hijri = document.getElementById('ibHijri');
  if (hijri) {
    try { hijri.textContent = new Intl.DateTimeFormat('id-ID-u-ca-islamic-umalqura', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date()); } catch (e) {}
  }
  const lat = parseFloat(root.dataset.lat) || -6.2;
  const lng = parseFloat(root.dataset.lng) || 106.816666;
  const rad = x => x * Math.PI / 180, deg = x => x * 180 / Math.PI;
  const fix = (a, b) => { a = a - b * Math.floor(a / b); return a < 0 ? a + b : a; };
  function sunPos(jd) {
    const D = jd - 2451545.0, g = fix(357.529 + 0.98560028 * D, 360), q = fix(280.459 + 0.98564736 * D, 360);
    const L = fix(q + 1.915 * Math.sin(rad(g)) + 0.020 * Math.sin(rad(2 * g)), 360), e = 23.439 - 0.00000036 * D;
    const RA = fix(deg(Math.atan2(Math.cos(rad(e)) * Math.sin(rad(L)), Math.cos(rad(L)))) / 15, 24);
    return { decl: deg(Math.asin(Math.sin(rad(e)) * Math.sin(rad(L)))), eqt: q / 15 - RA };
  }
  function julian(y, m, d) { if (m <= 2) { y -= 1; m += 12; } const A = Math.floor(y / 100), B = 2 - A + Math.floor(A / 4); return Math.floor(365.25 * (y + 4716)) + Math.floor(30.6001 * (m + 1)) + d + B - 1524.5; }
  function times(day) {
    const jd = julian(day.getFullYear(), day.getMonth() + 1, day.getDate()) - lng / (15 * 24);
    const mid = t => fix(12 - sunPos(jd + t).eqt, 24);
    const angle = (a, t, ccw) => { const dec = sunPos(jd + t).decl; const T = deg(Math.acos((-Math.sin(rad(a)) - Math.sin(rad(dec)) * Math.sin(rad(lat))) / (Math.cos(rad(dec)) * Math.cos(rad(lat))))) / 15; return mid(t) + (ccw ? -T : T); };
    const asr = t => { const dec = sunPos(jd + t).decl; const a = -deg(Math.atan(1 / (1 + Math.tan(rad(Math.abs(lat - dec)))))); return angle(a, t); };
    const tz = -day.getTimezoneOffset() / 60, adj = tz - lng / 15, ih = 2 / 60;
    const raw = { subuh: angle(20, 5 / 24, true), dzuhur: mid(12 / 24), ashar: asr(13 / 24), maghrib: angle(0.833, 18 / 24), isya: angle(18, 18 / 24) };
    const out = {};
    for (const k in raw) { const h = raw[k] + adj + ih; const dt = new Date(day.getFullYear(), day.getMonth(), day.getDate(), 0, 0, 0); dt.setMinutes(Math.round(h * 60)); out[k] = dt; }
    return out;
  }
  const hm = d => String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
  const names = { subuh: 'Subuh', dzuhur: 'Dzuhur', ashar: 'Ashar', maghrib: 'Maghrib', isya: 'Isya' };
  const [yy, mm, dd] = date.split('-').map(Number);
  const shown = times(new Date(yy, mm - 1, dd));
  root.querySelectorAll('[data-time]').forEach(el => { el.textContent = hm(shown[el.dataset.time]); });
  const card = document.getElementById('ibPrayer');
  if (card) {
    const tick = () => {
      const now = new Date();
      let list = Object.entries(times(now)).find(([, t]) => t > now);
      if (!list) { const tm = new Date(now); tm.setDate(tm.getDate() + 1); list = ['subuh', times(tm).subuh]; }
      const [k, t] = list, diff = Math.max(0, Math.floor((t - now) / 1000));
      document.getElementById('ibNextName').textContent = names[k];
      document.getElementById('ibNextTime').textContent = hm(t);
      document.getElementById('ibCountdown').innerHTML = '<i class="fa-regular fa-clock"></i> ' + Math.floor(diff / 3600) + 'j ' + Math.floor(diff % 3600 / 60) + 'm ' + (diff % 60) + 'd lagi';
    };
    tick(); setInterval(tick, 1000);
  }

  // ---------- Formulir hafalan: isi halaman & juz otomatis ----------
  const form = document.getElementById('ibHafalanForm');
  if (form && window.IB_SURAH) {
    const sel = form.querySelector('[data-surah]'), af = form.querySelector('[data-ayat-from]'), at = form.querySelector('[data-ayat-to]'), pg = form.querySelector('[data-page]'), jz = form.querySelector('[data-juz]');
    const pageOf = (s, a) => { const [cnt, start] = IB_SURAH[s]; const next = IB_SURAH[s + 1] ? IB_SURAH[s + 1][1] : 605; const span = Math.max(0, Math.min(604, next) - start); a = Math.max(1, Math.min(cnt, a)); return Math.min(604, start + Math.floor((a - 1) / cnt * span)); };
    const juzOf = p => p <= 21 ? 1 : Math.min(30, Math.floor((p - 2) / 20) + 1);
    const update = () => {
      const s = Number(sel.value); if (!s) return;
      const cnt = IB_SURAH[s][0];
      af.max = at.max = cnt;
      if (!at.value || Number(at.value) > cnt) at.value = cnt;
      const p = pageOf(s, Number(at.value) || cnt);
      pg.value = p; jz.value = juzOf(p);
    };
    sel.addEventListener('change', () => { at.value = ''; update(); });
    at.addEventListener('input', update);
  }

  // ---------- Pilihan periode laporan ----------
  const preset = document.getElementById('ibPreset');
  if (preset) {
    const f = document.getElementById('ibFrom'), t = document.getElementById('ibTo');
    const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    preset.addEventListener('change', () => {
      const now = new Date();
      if (preset.value === '7') { const a = new Date(now); a.setDate(a.getDate() - 6); f.value = iso(a); t.value = iso(now); }
      if (preset.value === 'bulan') { f.value = iso(new Date(now.getFullYear(), now.getMonth(), 1)); t.value = iso(now); }
      if (preset.value === 'lalu') { f.value = iso(new Date(now.getFullYear(), now.getMonth() - 1, 1)); t.value = iso(new Date(now.getFullYear(), now.getMonth(), 0)); }
    });
  }
})();
