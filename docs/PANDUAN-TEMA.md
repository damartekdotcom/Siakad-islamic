# Tampilan & Fitur Berbeda per Sekolah

Tiap sekolah bisa punya warna, font, gaya menu, logo, nama aplikasi, teks login, dan daftar fitur sendiri.
Semua diatur dari **damartek.com > Siakad SaaS > Langganan Sekolah > Kelola**. Kode tetap satu.

Unggah satu kali saja. Setelah itu, mengubah desain atau fitur sekolah (termasuk sekolah baru) cukup diklik di panel, tanpa upload apa pun.

## Isi folder

| File | Untuk |
|---|---|
| `update-siakad.zip` | 4 file yang berubah/baru di aplikasi sekolah (sekolah.damartek.com). **Pakai ini.** |
| `siakad-lengkap.zip` | Seluruh aplikasi sekolah (tanpa `config/config.php`). Pakai bila ekstrak sebagian pernah gagal. |
| `update-damartek.zip` | 2 file panel Damartek: `app/modules/saas/saas.php`, `app/views/saas/school.php` |
| `kembalikan-siakad.zip`, `kembalikan-damartek.zip` | Versi sebelumnya, untuk membatalkan |
| `sql/03_tema_fitur.sql` | Opsional. Kolom dibuat otomatis, SQL ini hanya bila ingin manual |

> Panel Damartek: **jangan** pakai `damartek-lengkap.zip` lama dari folder `perbaikan-500`, karena panel Anda sekarang sudah punya menu lain (Jam Masjid TV, Mutabaah, dll.). Cukup 2 file di `update-damartek.zip`.

## Langkah pasang (± 5 menit)

1. **Cadangkan dulu** lewat File Manager hosting: unduh `includes/bootstrap.php` dan `role-permissions.php` (folder sekolah) serta `app/modules/saas/saas.php` dan `app/views/saas/school.php` (folder damartek).
2. **Aplikasi sekolah**: unggah `update-siakad.zip` ke folder aplikasi sekolah (folder yang berisi `login.php`, `includes/`, `assets/`), lalu **Extract** di sana dan pilih timpa. Hasilnya harus ada:
   - `includes/theme.php` (baru)
   - `tema.php` (baru, sejajar dengan `login.php`)
   - `includes/bootstrap.php` dan `role-permissions.php` (diperbarui)
3. **Panel Damartek**: unggah `update-damartek.zip` ke folder damartek (yang berisi `index.php` dan `app/`), Extract, timpa.
4. Buka damartek.com > Langganan Sekolah > **Kelola** salah satu sekolah. Akan muncul dua kotak baru: **Tampilan portal** dan **Fitur yang aktif**.

## Cara pakai

**Tampilan portal**
- Centang *Pakai tampilan khusus untuk sekolah ini*.
- Klik salah satu tema siap pakai (Hijau Islami, Zamrud, Ungu, Merah Marun, Oranye, Navy Klasik) atau pilih warna sendiri.
- Atur *Menu samping* (gelap, hitam, warna utama, putih), *Gaya tampilan* (standar, lembut, tegas/kotak, islami bermotif), dan *Huruf*.
- Isi nama aplikasi, logo, teks login, dan teks footer bila perlu. Kotak pratinjau ikut berubah.
- Klik **Simpan tampilan**, lalu **Lihat portal**. Berlaku untuk admin, guru, BK, bendahara, orang tua, siswa, dan halaman login.
- Matikan centang untuk kembali ke tampilan bawaan (biru).

**Fitur yang aktif**
- Hapus centang fitur yang tidak dipakai sekolah itu, atau klik paket cepat *Dasar / Standar / Lengkap*, lalu **Simpan fitur**.
- Fitur yang dimatikan hilang dari menu semua peran (termasuk superadmin sekolah) dan dari ikon portal siswa. Bila alamatnya dibuka langsung, muncul halaman "Fitur tidak tersedia".
- Data lama tidak dihapus. Begitu diaktifkan lagi, datanya muncul kembali.
- Kelompok *Modul tambahan* disiapkan untuk fitur dari proposal yang sedang dikerjakan terpisah; sebelum modulnya terpasang, centangnya belum berpengaruh apa-apa.

## Catatan

- Sekolah yang tidak diatur tampil persis seperti sebelumnya.
- Bila tampilan belum berubah setelah disimpan, muat ulang halaman (Ctrl+F5). Di HP yang memasang aplikasi (PWA), tutup lalu buka lagi aplikasinya.
- Nama dan ikon aplikasi yang sudah *terpasang* di layar HP berasal dari `manifest.json` yang sama untuk semua sekolah, jadi belum ikut berubah. Logo di dalam aplikasi, judul tab, dan halaman login sudah ikut.
- Halaman Mutabaah/Ibadah siswa tetap memakai tema hijaunya sendiri.

## Membatalkan

Ekstrak `kembalikan-siakad.zip` di folder sekolah dan `kembalikan-damartek.zip` di folder damartek (timpa). Boleh juga menghapus `includes/theme.php` dan `tema.php`. Kolom `theme_json`/`features_json` boleh dibiarkan; tidak mengganggu.

Bila muncul error 500 setelah update: unggah `siakad-lengkap.zip` (ekstrak penuh, `config/config.php` Anda tidak ikut tertimpa), atau gunakan `cek-error-siakad.php` dari folder `perbaikan-500`.
