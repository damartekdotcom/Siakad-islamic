# Siakad Islamic (Sekolah Pintar)

Sistem informasi akademik sekolah Islam berbasis PHP 8 + MySQL/MariaDB. Satu instalasi melayani banyak sekolah (multi-tenant SaaS): sekolah baru cukup didaftarkan dari panel **Damartek**, tanpa database baru dan tanpa unggah ulang kode. Tampilan admin bergaya dashboard, sedangkan portal siswa dan orang tua bergaya aplikasi HP (PWA, bisa dipasang di Android dan iPhone).

> Semua gambar di bawah diambil dari aplikasi ini dengan **data demo fiktif**, bukan data siswa sungguhan.

## Fitur utama

- **Multi-sekolah (SaaS)**: tiap sekolah punya alamat, tema, fitur aktif, dan masa langganan sendiri.
- **Data master**: siswa, guru & staff, kelas & jurusan, mata pelajaran, jadwal.
- **Presensi**: GPS + foto, absensi QR, rekap kehadiran, notifikasi ke orang tua.
- **Pembelajaran**: LMS & materi, tugas & pengumpulan, bank soal & remidi, ujian CBT, forum kelas.
- **Akademik**: nilai & e-Raport, kurikulum, periode, jurnal mengajar, kenaikan kelas.
- **Kesiswaan**: profil, kartu pelajar ber-QR, mutasi, cuti, alumni & tracer, BK, ekstrakurikuler.
- **Mutabaah yaumiyah & hafalan**: siswa mencatat ibadah harian dan setoran hafalan (surah, ayat, juz, halaman), mengirim laporan ke guru, lalu guru memeriksa dan mencetak laporannya.
- **Keuangan**: tagihan, verifikasi bukti transfer, tunggakan & pengingat, potongan/beasiswa, pengeluaran, tabungan siswa, E-Kantin.
- **Kepegawaian**: data pegawai, absensi, izin & cuti, penilaian kinerja, beban mengajar.
- **PPDB online**: pendaftaran, verifikasi berkas, pengumuman.
- **Administrasi**: laporan & statistik, arsip surat, impor Excel, cadangan data, hak akses per peran, notifikasi.

## Galeri fitur

### Login & Dashboard

| Halaman login | Dashboard admin |
|---|---|
| <img src="docs/screenshots/00-login.png" alt="Halaman login"> | <img src="docs/screenshots/01-dashboard-admin.png" alt="Dashboard admin"> |

| Dashboard guru |
|---|
| <img src="docs/screenshots/49-dashboard-guru.png" alt="Dashboard guru"> |

### Data Master

| Data siswa | Data guru & staff |
|---|---|
| <img src="docs/screenshots/02-data-siswa.png" alt="Data siswa"> | <img src="docs/screenshots/03-data-guru.png" alt="Data guru & staff"> |

| Kelas & jurusan | Jadwal pelajaran |
|---|---|
| <img src="docs/screenshots/04-kelas-jurusan.png" alt="Kelas & jurusan"> | <img src="docs/screenshots/05-jadwal-pelajaran.png" alt="Jadwal pelajaran"> |

### Presensi

| Presensi siswa (GPS & foto) | Absensi QR & rekap |
|---|---|
| <img src="docs/screenshots/06-presensi.png" alt="Presensi siswa (GPS & foto)"> | <img src="docs/screenshots/31-absensi-qr.png" alt="Absensi QR & rekap"> |

### Pembelajaran (LMS)

| LMS & materi | Bank soal & remidi |
|---|---|
| <img src="docs/screenshots/07-lms-materi.png" alt="LMS & materi"> | <img src="docs/screenshots/08-soal-pilihan-ganda.png" alt="Bank soal & remidi"> |

| Tugas | Tugas & pengumpulan |
|---|---|
| <img src="docs/screenshots/09-tugas.png" alt="Tugas"> | <img src="docs/screenshots/29-tugas-pengumpulan.png" alt="Tugas & pengumpulan"> |

| Ujian CBT | Forum kelas |
|---|---|
| <img src="docs/screenshots/10-ujian-cbt.png" alt="Ujian CBT"> | <img src="docs/screenshots/30-forum-kelas.png" alt="Forum kelas"> |

### Akademik & Nilai

| Nilai & e-Raport | Akademik & nilai |
|---|---|
| <img src="docs/screenshots/11-nilai-eraport.png" alt="Nilai & e-Raport"> | <img src="docs/screenshots/21-akademik-nilai.png" alt="Akademik & nilai"> |

| Rapor | Kurikulum |
|---|---|
| <img src="docs/screenshots/22-akademik-rapor.png" alt="Rapor"> | <img src="docs/screenshots/23-akademik-kurikulum.png" alt="Kurikulum"> |

| Jurnal mengajar |
|---|
| <img src="docs/screenshots/24-akademik-jurnal.png" alt="Jurnal mengajar"> |

### Kesiswaan

| Profil kesiswaan | Kartu pelajar |
|---|---|
| <img src="docs/screenshots/25-kesiswaan.png" alt="Profil kesiswaan"> | <img src="docs/screenshots/26-kesiswaan-kartu.png" alt="Kartu pelajar"> |

| Mutasi siswa | Alumni & tracer |
|---|---|
| <img src="docs/screenshots/27-kesiswaan-mutasi.png" alt="Mutasi siswa"> | <img src="docs/screenshots/28-kesiswaan-alumni.png" alt="Alumni & tracer"> |

| Bimbingan konseling | Ekstrakurikuler |
|---|---|
| <img src="docs/screenshots/12-bimbingan-konseling.png" alt="Bimbingan konseling"> | <img src="docs/screenshots/18-ekstrakurikuler.png" alt="Ekstrakurikuler"> |

### Mutabaah Yaumiyah & Hafalan (Guru)

| Mutabaah & hafalan (guru) | Laporan mutabaah masuk |
|---|---|
| <img src="docs/screenshots/47-mutabaah-guru.png" alt="Mutabaah & hafalan (guru)"> | <img src="docs/screenshots/48-mutabaah-laporan-guru.png" alt="Laporan mutabaah masuk"> |

### Keuangan

| Tagihan & pembayaran | Tunggakan & pengingat |
|---|---|
| <img src="docs/screenshots/32-keuangan.png" alt="Tagihan & pembayaran"> | <img src="docs/screenshots/33-keuangan-tunggakan.png" alt="Tunggakan & pengingat"> |

| Pengeluaran | Daftar tagihan |
|---|---|
| <img src="docs/screenshots/34-keuangan-pengeluaran.png" alt="Pengeluaran"> | <img src="docs/screenshots/13-tagihan-pembayaran.png" alt="Daftar tagihan"> |

| Tabungan siswa | E-Kantin |
|---|---|
| <img src="docs/screenshots/14-tabungan-siswa.png" alt="Tabungan siswa"> | <img src="docs/screenshots/15-e-kantin.png" alt="E-Kantin"> |

### Kepegawaian

| Data pegawai | Absensi pegawai |
|---|---|
| <img src="docs/screenshots/35-kepegawaian.png" alt="Data pegawai"> | <img src="docs/screenshots/36-kepegawaian-absensi.png" alt="Absensi pegawai"> |

| Penilaian kinerja |
|---|
| <img src="docs/screenshots/37-kepegawaian-kinerja.png" alt="Penilaian kinerja"> |

### PPDB / Penerimaan Siswa Baru

| PPDB online | SPMB / PPDB |
|---|---|
| <img src="docs/screenshots/40-ppdb-online.png" alt="PPDB online"> | <img src="docs/screenshots/16-spmb-ppdb.png" alt="SPMB / PPDB"> |

### Laporan & Administrasi

| Laporan & statistik | Laporan kehadiran |
|---|---|
| <img src="docs/screenshots/38-laporan-statistik.png" alt="Laporan & statistik"> | <img src="docs/screenshots/39-laporan-kehadiran.png" alt="Laporan kehadiran"> |

| Perpustakaan | Berita & pengumuman |
|---|---|
| <img src="docs/screenshots/17-perpustakaan.png" alt="Perpustakaan"> | <img src="docs/screenshots/19-berita-pengumuman.png" alt="Berita & pengumuman"> |

| Arsip surat | Impor data Excel |
|---|---|
| <img src="docs/screenshots/20-arsip-surat.png" alt="Arsip surat"> | <img src="docs/screenshots/41-impor-excel.png" alt="Impor data Excel"> |

| Cadangan data |
|---|
| <img src="docs/screenshots/42-cadangan-data.png" alt="Cadangan data"> |

### Pengaturan

| Pengguna, pendaftaran & role | Pengaturan sekolah |
|---|---|
| <img src="docs/screenshots/43-pengguna.png" alt="Pengguna, pendaftaran & role"> | <img src="docs/screenshots/44-pengaturan-sekolah.png" alt="Pengaturan sekolah"> |

| Hak akses fitur per peran | Notifikasi admin |
|---|---|
| <img src="docs/screenshots/45-hak-akses-peran.png" alt="Hak akses fitur per peran"> | <img src="docs/screenshots/46-notifikasi-admin.png" alt="Notifikasi admin"> |

### Portal Siswa (mobile)

| Beranda siswa | Jadwal | Nilai | Tugas | Tagihan | Daftar akun siswa |
|---|---|---|---|---|---|
| <img src="docs/screenshots/50-portal-siswa.png" width="200" alt="Beranda siswa"> | <img src="docs/screenshots/57-siswa-jadwal.png" width="200" alt="Jadwal"> | <img src="docs/screenshots/54b-siswa-nilai.png" width="200" alt="Nilai"> | <img src="docs/screenshots/55-siswa-tugas.png" width="200" alt="Tugas"> | <img src="docs/screenshots/56-siswa-keuangan.png" width="200" alt="Tagihan"> | <img src="docs/screenshots/61-daftar-akun.png" width="200" alt="Daftar akun siswa"> |

### Ibadah & Hafalan Siswa (mobile)

| Catat ibadah harian | Statistik ibadah | Setoran hafalan | Kirim laporan ke guru |
|---|---|---|---|
| <img src="docs/screenshots/51-ibadah-mutabaah.png" width="200" alt="Catat ibadah harian"> | <img src="docs/screenshots/52-ibadah-statistik.png" width="200" alt="Statistik ibadah"> | <img src="docs/screenshots/53-ibadah-hafalan.png" width="200" alt="Setoran hafalan"> | <img src="docs/screenshots/54-ibadah-kirim-ke-guru.png" width="200" alt="Kirim laporan ke guru"> |

### Portal Orang Tua (mobile)

| Portal orang tua | Tagihan anak |
|---|---|
| <img src="docs/screenshots/58-portal-orang-tua.png" width="200" alt="Portal orang tua"> | <img src="docs/screenshots/59-ortu-keuangan.png" width="200" alt="Tagihan anak"> |

### Tema per Sekolah

Setiap sekolah bisa punya warna, font, dan logo sendiri, diatur dari panel Damartek.

| Login, tema Hijau Islami | Admin, tema Hijau Islami |
|---|---|
| <img src="docs/screenshots/tema-1-login-hijau-islami.png" alt="Login, tema Hijau Islami"> | <img src="docs/screenshots/tema-2-admin-hijau-islami.png" alt="Admin, tema Hijau Islami"> |

| Admin, tema Zamrud | Orang tua, tema Navy |
|---|---|
| <img src="docs/screenshots/tema-4-admin-zamrud.png" alt="Admin, tema Zamrud"> | <img src="docs/screenshots/tema-5-orangtua-navy.png" alt="Orang tua, tema Navy"> |

## Struktur folder

| Folder / file | Isi |
|---|---|
| `*.php` (folder utama) | Halaman aplikasi |
| `includes/` | Bootstrap, multi-tenant (`tenant.php`), tema, ibadah, modul akademik tambahan |
| `views/` | Header, footer, layout portal siswa |
| `assets/` | CSS, JS (PWA), ikon |
| `config/config.example.php` | Contoh konfigurasi; salin menjadi `config/config.php` |
| `database/schema.sql` | Skema awal |
| `database/migrations/` | Migrasi SaaS, mutabaah & hafalan, tema, fitur proposal |
| `docs/` | Panduan pasang, analisis fitur, riwayat pembaruan, screenshot |

## Instalasi singkat

1. Salin `config/config.example.php` menjadi `config/config.php`, lalu isi akun database. File ini sengaja tidak disimpan di GitHub.
2. Buka aplikasi di browser. Tabel dibuat otomatis bila `auto_setup` aktif, atau impor `database/schema.sql` lalu file di `database/migrations/` secara berurutan.
3. Login awal: `admin` / `Admin123!`. Segera ganti password ini.

Panduan lengkap: [PANDUAN-SAAS](docs/PANDUAN-SAAS.md), [PANDUAN-TEMA](docs/PANDUAN-TEMA.md), [PANDUAN-FITUR-PROPOSAL](docs/PANDUAN-FITUR-PROPOSAL.md). Riwayat perubahan ada di [RIWAYAT-PEMBARUAN](docs/RIWAYAT-PEMBARUAN.md).
