# Fitur Proposal SIAKAD: Cara Pasang

Paket ini menambahkan fitur dari proposal yang **belum ada** di aplikasi sekolah. Fitur yang sudah ada tidak dibuat ulang (rinciannya di `ANALISIS-CELAH.md`).
Paket ini **sudah termasuk** tampilan & fitur per sekolah dari folder `tema-sekolah`, jadi cukup pasang satu zip ini di aplikasi sekolah.

## Isi folder

| File | Untuk |
|---|---|
| `siakad-lengkap-fitur.zip` | Seluruh aplikasi sekolah (tanpa `config/config.php`). **Pakai ini.** |
| `kembalikan-siakad-fitur.zip` | 5 file lama yang diubah, untuk membatalkan |
| `sql/03_fitur_proposal.sql` | Opsional. Tabel dibuat otomatis saat aplikasi pertama dibuka |
| `ANALISIS-CELAH.md` | Daftar 126 fitur: sudah ada / sebagian / dibuat sekarang / ditunda |

Panel Damartek tidak perlu diubah. Bila `update-damartek` dari folder `tema-sekolah` sudah terpasang, kotak *Fitur yang aktif > Modul tambahan* di halaman Kelola sekarang benar-benar menyalakan/mematikan modul baru ini per sekolah.

## Langkah pasang (± 10 menit)

1. **Cadangkan dulu**: di File Manager, kompres (Compress) seluruh folder aplikasi sekolah lalu unduh. Ekspor juga database Siakad dari phpMyAdmin.
2. Unggah `siakad-lengkap-fitur.zip` ke folder aplikasi sekolah (folder yang berisi `login.php`, `includes/`, `assets/`).
3. Klik **Extract** di folder itu dan pilih timpa. `config/config.php` Anda tidak ada di dalam zip, jadi tidak tertimpa.
4. Login sebagai super admin. Pada pembukaan pertama, aplikasi membuat 29 tabel baru dan beberapa kolom tambahan (beberapa detik). Setiap sekolah lain (`/s/nama-sekolah/`) dibuat otomatis saat admin sekolah itu login.
5. Cek menu samping: muncul **Akademik & Nilai, Kesiswaan, Keuangan, Kepegawaian, Absensi QR & Rekap, Tugas & Pengumpulan, Forum Kelas, Laporan & Statistik, PPDB Online, Impor Data Excel, Cadangan Data, Notifikasi Saya**, dan untuk akun orang tua **Portal Orang Tua**.

## Atur sekali setelah pasang

- **Akademik & Nilai > Periode**: pastikan tahun ajaran dan semester aktif benar.
- **Akademik & Nilai > Kurikulum**: pasang mapel per kelas beserta guru pengampunya. Guru hanya bisa mengisi nilai mapel yang diampu.
- **Akademik & Nilai > Bobot & istilah**: bobot harian/tugas/UTS/UAS, KKM, predikat, dan istilah (mis. "Kelas" diganti "Halaqah").
- **Kesiswaan > Akun orang tua**: buat akun orang tua dan hubungkan ke anaknya (satu orang tua bisa beberapa anak).
- **Keuangan > Jenis pembayaran**, lalu **Buat tagihan** (bisa sekaligus beberapa bulan).
- **Absensi QR & Rekap > Pengaturan**: pilih mode (QR atau GPS, QR saja, GPS saja, atau wajib keduanya) dan jam batas terlambat. Cetak kartu di **Kesiswaan > Kartu**.
- **PPDB Online > Pengaturan & tautan**: buka pendaftaran dan bagikan tautan formulir publik.
- **Cadangan Data**: cadangan otomatis harian sudah aktif. Unduh salinannya sesekali.

## Perubahan pada halaman lama

- **Profil**: ada kotak *Ganti kata sandi*.
- **Jadwal Pelajaran**: menolak jadwal yang bentrok (kelas, guru, atau ruang di jam yang sama).
- **Presensi selfie**: mengikuti mode di Absensi QR (bila mode "QR saja", presensi selfie ditutup).
- **Nilai, Presensi, Tagihan** untuk akun siswa/orang tua: sekarang hanya menampilkan data anaknya sendiri. Sebelumnya daftar ini menampilkan data semua siswa.
- **Hak Akses Fitur per Peran**: modul baru ikut muncul di matriks.

## Yang belum dibuat (butuh layanan pihak ketiga atau keputusan Anda)

Virtual Account bank (C04), gateway WhatsApp/email otomatis (E10; sekarang memakai tombol kirim WA manual), penggajian (D10), multi-bahasa (H09), API (H11), SSO (H12), mode gelap (H08), dan fitur khusus kampus (A06, A19, B10, B11).

## Membatalkan

1. Ekstrak `kembalikan-siakad-fitur.zip` di folder aplikasi sekolah (timpa). Menu baru hilang dan halaman lama kembali seperti sebelumnya.
2. Agar halaman baru tidak bisa dibuka lewat alamat langsung, hapus file berikut: `akademik.php`, `kesiswaan.php`, `keuangan.php`, `kepegawaian.php`, `absensi_qr.php`, `portal_ortu.php`, `notifikasi.php`, `tugas.php`, `forum.php`, `laporan.php`, `ppdb_online.php`, `impor.php`, `backup.php`, `kartu-verify.php`, serta `includes/akademik-plus.php`, `includes/backup.php`, `includes/jadwal-otomatis.php`, `includes/rapor-print.php`, `assets/css/akademik-plus.css`.
3. Tabel dan kolom baru boleh dibiarkan. Data lama tidak diubah.

Bila muncul error 500 setelah update, kemungkinan ekstrak tidak lengkap: ulangi langkah 2 dan 3 dengan zip yang sama.
