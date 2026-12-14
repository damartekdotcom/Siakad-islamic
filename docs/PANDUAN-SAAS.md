# Panduan Pasang: Siakad Sewa (Langganan) + Mutabaah Yaumiyah + Hafalan

Paket ini berisi **file yang berubah/baru saja**. Kode lain, `config.php`, folder unggahan, dan data lama Anda tidak disentuh.
Uji dulu di salinan (subdomain/folder uji + salinan database) sebelum dipasang di situs utama, dan **backup file + database** sebelum menimpa.

## Isi paket

| File | Untuk |
|---|---|
| `siakad-patch.zip` | Diekstrak di folder aplikasi Siakad (menimpa 6 file, menambah 8 file) |
| `damartek-patch.zip` | Diekstrak di folder aplikasi Damartek (menimpa 3 file, menambah 3 file) |
| `sql/01_saas_registry.sql` | Tabel daftar sekolah & pembayaran (opsional, dibuat otomatis) |
| `sql/02_mutabaah_hafalan.sql` | Tabel mutabaah & hafalan sekolah utama (opsional, dibuat otomatis) |

`config/config.php` Siakad **tidak** ada di paket, jadi koneksi database lama tetap dipakai.

## Langkah 1 — Siakad

1. Backup folder Siakad dan database-nya.
2. Ekstrak `siakad-patch.zip` ke folder Siakad (pilih *timpa*).
   - Berkas baru: `.htaccess`, `includes/tenant.php`, `includes/ibadah.php`, `ibadah.php`, `ibadah-guru.php`, `ibadah-print.php`, `assets/js/ibadah.js`, `assets/css/ibadah.css`.
   - Berkas diubah: `includes/bootstrap.php`, `includes/cleanup.php`, `includes/letters.php`, `student-portal.php`, `views/header.php`, `views/student-header.php`.
   - Bila folder Siakad sudah punya `.htaccess` sendiri, gabungkan isinya (jangan hapus aturan lama).
3. (Opsional) Jalankan dua file di folder `sql/` lewat phpMyAdmin pada database Siakad. Kalau dilewati, tabel dibuat sendiri saat aplikasi dibuka.
4. Buka Siakad seperti biasa. Sekolah yang sekarang otomatis tercatat sebagai **sekolah utama** (tabel lama, tanpa perubahan data).

Butuh PHP 8.1 atau lebih baru (Hostinger: hPanel → PHP Configuration).

## Langkah 2 — Damartek (panel kontrol)

1. Backup folder Damartek.
2. Ekstrak `damartek-patch.zip` ke folder Damartek (timpa `app/router.php`, `app/bootstrap.php`, `config.example.php`).
3. Tambahkan di `config.php` Damartek (isi dengan data database **Siakad**, sama seperti di `config/config.php` Siakad):

```php
define('SIAKAD_DB_HOST', 'localhost');
define('SIAKAD_DB_NAME', 'nama_database_siakad');
define('SIAKAD_DB_USER', 'user_database_siakad');
define('SIAKAD_DB_PASS', 'password_database_siakad');
define('SIAKAD_BASE_URL', 'https://alamat-siakad-anda');
```

   Di Hostinger, kalau kedua database di akun yang sama, `localhost` sudah cukup.
4. Login Damartek sebagai admin → menu **Siakad SaaS → Langganan Sekolah**.

## Menyewakan ke sekolah baru

1. Damartek → Langganan Sekolah → **Tambah sekolah penyewa**: nama, alamat portal (mis. `sdit-alfalah`), paket, harga, tanggal mulai & berakhir, masa tenggang, username + password admin sekolah.
2. Berikan alamat `https://alamat-siakad-anda/s/sdit-alfalah/` ke sekolah. Saat pertama dibuka, tabel sekolah dibuat otomatis (berawalan `t{nomor}_` di database yang sama) dan akun admin sekolah siap dipakai. **Tidak perlu membuat database atau mengunggah kode lagi.**
3. Data tiap sekolah terpisah; login di satu portal tidak berlaku di portal lain.
4. Domain sendiri (opsional): arahkan domain/subdomain sekolah ke folder Siakad yang sama (hPanel → Domains/Subdomains, document root = folder Siakad), lalu isi kolom *Domain sendiri*.

## Mengatur masa aktif

- **Perpanjang**: halaman sekolah → *Catat pembayaran & perpanjang* (1/3/6/12/24 bulan atau sampai tanggal). Riwayat pembayaran tersimpan.
- Admin sekolah melihat peringatan di atas halaman saat sisa ≤ 14 hari; Damartek menampilkan lencana di menu.
- Lewat tanggal berakhir + masa tenggang: portal menampilkan **"Masa langganan berakhir"** dan tidak bisa dipakai sampai diperpanjang. Data tidak dihapus.
- **Tangguhkan / Aktifkan lagi**: menghentikan akses kapan saja.
- **Reset akun admin sekolah** bila sekolah lupa password.
- **Hapus permanen**: menghapus semua tabel sekolah itu (harus mengetik alamat portal untuk konfirmasi). Sekolah utama tidak bisa dihapus.

## Fitur Mutabaah Yaumiyah & Hafalan

- **Siswa** (tampilan HP): portal siswa → ikon **Ibadah** / **Hafalan**, atau menu *Ibadah & Hafalan*.
  - Beranda: jadwal shalat & hitung mundur (dari koordinat sekolah di pengaturan, default Jakarta), tanggal Hijriah, ceklis 5 shalat (jamaah/munfarid/masbuk, tepat waktu, rawatib).
  - Ibadah: sunnah (dhuha, tahajud, witir), puasa, tilawah, dzikir + tasbih, sedekah, shalawat, kajian, amalan lain buatan sendiri.
  - Statistik 7/30 hari/bulan ini, peta harian.
  - Hafalan: setor surat + ayat; juz dan halaman (mushaf Madinah 604 hlm) terisi otomatis; progres "sampai surat apa, juz berapa, halaman berapa".
  - Kirim: pilih periode → kirim ke guru (default wali kelas); siswa bisa mencetak laporannya sendiri.
- **Guru / wali kelas / admin**: menu **Mutabaah & Hafalan** → laporan masuk (beri catatan, siswa dapat notifikasi), rekap per kelas, detail per siswa, verifikasi setoran hafalan (terima/tolak + kelancaran), input setoran langsung.
- **Cetak** (A4, kop sekolah, tanda tangan): laporan siswa, rekap kelas, detail semua siswa, rekap hafalan kelas, riwayat hafalan siswa.

## Jika ada masalah

- Halaman `/s/nama-sekolah/` 404 dari server: pastikan `.htaccess` terunggah dan mod_rewrite aktif (Hostinger aktif secara default).
- Damartek menampilkan "Database Siakad belum tersambung": cek konstanta `SIAKAD_*` di `config.php` Damartek.
- Mengembalikan seperti semula: pulihkan backup file. Tabel tambahan (`saas_*`, `ibadah_*`, `hafalan_records`, `t{n}_*`) tidak mengganggu versi lama.

## Pindah ke sekolah.damartek.com (alamat utama disembunyikan)

1. hPanel → Domains → Subdomains: buat `sekolah.damartek.com`, catat foldernya.
2. File Manager: pindahkan (Move) **semua** isi folder lmsgreen ke folder baru, termasuk `.htaccess`, `config/` dan `storage/`.
3. Ekstrak `pindah-sekolah/update-siakad.zip` di folder baru (timpa).
4. Edit `config/config.php` Siakad, tambahkan sebelum `];`: `'root_redirect' => 'https://damartek.com',`
5. Ekstrak `pindah-sekolah/update-damartek.zip` di `public_html` Damartek (timpa), lalu di `config.php` Damartek ubah `SIAKAD_BASE_URL` menjadi `https://sekolah.damartek.com`.
6. Damartek → Langganan Sekolah → sekolah utama → ubah **Alamat portal** (bawaan `utama`) bila perlu → Simpan.
7. Hapus subdomain lmsgreen setelah semuanya jalan.

Hasilnya: `sekolah.damartek.com` dialihkan ke damartek.com; setiap sekolah hanya bisa dibuka lewat alamat yang terdaftar di Langganan Sekolah (`https://sekolah.damartek.com/s/{alamat}/` atau domain sendiri).
