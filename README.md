# Aplikasi Sekolah Damartek — MVP Portal Siswa

Starter aplikasi berbasis PHP 8 + MySQL/MariaDB dengan frontend portal siswa bergaya mobile app dan backend responsif bergaya AdminLTE.

## Menjalankan di XAMPP (tanpa membuka halaman install)
1. Ekstrak folder `aplikasi_sekolah_damartek` ke `C:\xampp\htdocs\`.
2. Jalankan Apache dan MySQL di XAMPP.
3. Buka `http://localhost/aplikasi_sekolah_damartek/`.
4. Database dan tabel akan dibuat otomatis saat pertama dibuka jika user database memiliki izin membuat database/tabel.
5. Login awal: `admin` / `Admin123!`.

Konfigurasi lokal tersedia di `config/config.php`. Untuk XAMPP standar username database `root` dan password kosong. Ubah konfigurasi tersebut jika lingkungan Kakang berbeda. Jika akun MySQL tidak boleh membuat database, buat database `sekolah_damartek` melalui phpMyAdmin lalu import `database/schema.sql`.

## Fitur starter
- Login/logout, session regeneration, password hashing, CSRF pada formulir, audit log dasar.
- Menu berdasarkan role.
- Dashboard backend dan portal siswa mobile-first dengan bottom navigation.
- Data master dasar: siswa, kelas, mata pelajaran, pengumuman.
- Tampilan daftar untuk guru, jadwal, presensi, materi, tugas, ujian, dan pengguna.
- Struktur tabel tambahan untuk nilai, BK, tabungan, produk kantin, SPMB, perpustakaan, dan ekstrakurikuler.

## Penting
Portal menampilkan data terkait akun bila data siswa memiliki `user_id` yang terhubung ke akun login (atau NISN cocok dengan username). Menu yang belum memiliki alur transaksi lengkap tetap merupakan kerangka awal dan belum boleh dipakai sebagai sistem produksi tanpa implementasi, pengujian, serta review keamanan lanjutan. Fitur WhatsApp Gateway, CBT penuh, e-wallet, face recognition, rapor PDF, workflow SPMB penuh, dan E-Kantin checkout belum selesai.

Segera ganti password demo. Jangan gunakan data pribadi siswa nyata pada server publik sebelum keamanan dan privasi ditinjau.

## Pembaruan Sekolah Pintar
- **Biodata siswa**: tempat lahir, tanggal lahir, jenis kelamin, golongan darah, nama ayah, dan nama ibu pada form tambah/edit dan tabel Data Siswa, serta kartu Biodata di portal siswa. Kolom baru dibuat otomatis (atau jalankan `database/update_biodata_siswa.sql`).
- **PWA "Sekolah Pintar"**: `manifest.json`, `sw.js`, `offline.html`, ikon di `assets/icons/`. Siswa dapat memasang aplikasi dari tombol "Pasang aplikasi" di halaman login/portal (butuh HTTPS). Halaman PHP selalu diambil dari server; hanya CSS/JS/ikon yang di-cache.
  - Popup di tengah layar HP (`assets/js/pwa.js`) pada halaman login, daftar, dan portal siswa: Android/Chrome menampilkan tombol **Install sekarang**; browser tanpa tombol install (Samsung Internet, Firefox) dan **iPhone/iPad** menampilkan panduan langkah demi langkah (iPhone: Bagikan → Tambah ke Layar Utama). Bila ditutup, popup muncul lagi setelah 24 jam.
  - Versi iPhone: ikon 180×180, layar pembuka (splash) untuk iPhone SE s.d. iPhone 16 Pro Max di `assets/icons/splash/`, judul & status bar aplikasi.
  - Popup **izin akses** (lokasi/GPS, kamera, notifikasi) muncul setelah aplikasi dipasang dan saat pertama dibuka dari layar utama; bisa dibuka lagi lewat tombol "Izin akses aplikasi" di portal. Browser selalu meminta persetujuan pengguna — izin tidak bisa diberikan otomatis.
  - `.htaccess` mengirim header `Permissions-Policy` (kamera & lokasi untuk situs ini). `sw.js` sudah siap menampilkan notifikasi push, tetapi pengiriman push dari server belum dipasang.
- **Favicon** dari logo Sekolah Pintar di semua halaman.
- **Mutabaah & Hafalan (guru)**: tab *Input mutabaah* untuk menambah, mengubah, dan menghapus catatan ibadah harian siswa per kelas/siswa/tanggal; tab *Hafalan* kini punya riwayat setoran dengan tombol Edit dan Hapus.
- **Tombol mata** untuk menampilkan/menyembunyikan sandi pada semua kolom password (login, daftar, form admin).


## Fitur tambahan revisi
- Login mobile-first.
- Registrasi akun siswa publik dengan password/repassword dan persetujuan admin.
- Admin dapat menetapkan role, menyetujui/menolak pendaftaran, dan mengaktifkan/menonaktifkan akun.
- Form Data Siswa dapat membuat akun login.
- Menu Data Siswa menyediakan formulir tambah kelas/jurusan, sementara menu Kelas & Jurusan tetap tersedia.
- Data Guru & Staff mendukung tambah, edit, role login, password/repassword, dan status aktif/keluar/dipecat/nonaktif.

## Pembaruan V5
- Ikon lonceng notifikasi admin, daftar notifikasi, Tandai Dibaca, hapus per item, dan Clear All.
- Input yang berhasil melalui modul admin menghasilkan notifikasi; pendaftaran akun dan permintaan lupa password juga mengirim notifikasi.
- Admin dapat mengubah password dari notifikasi lupa password jika identitas cocok dengan akun yang terdaftar.
- Email ditambahkan pada formulir dan tabel Data Siswa.
- Menu Mata Pelajaran terpisah dihilangkan. Mata pelajaran dan guru mapel dikelola dari Jadwal Pelajaran dengan fungsi tambah, edit, dan hapus.
- Kelas & Jurusan memiliki fungsi tambah, edit, dan hapus.
- Kolom/tabel baru dibuat otomatis melalui auto_setup saat aplikasi dijalankan dengan izin database yang sesuai.


## Fitur tambahan V6
- Form edit siswa mendukung pembaruan username dan reset password login dengan repassword.
- Wali kelas dan guru mapel dipilih dari Data Guru & Staff yang aktif.
- Presensi kelas per tanggal: Masuk, Alpa, atau Sakit; alasan sakit wajib diisi dan dapat dilihat superadmin.
- Presensi siswa mandiri menggunakan foto selfie, GPS, radius lokasi sekolah, serta tombol Masuk dan Pulang. Admin harus mengatur alamat, koordinat latitude/longitude, dan radius pada menu Presensi.
- LMS & Materi mendukung tambah, edit, hapus, detail pembelajaran, kelas/jurusan, mata pelajaran, dan tautan file/video.

Catatan: akses kamera/GPS pada browser produksi membutuhkan HTTPS (kecuali localhost). Ambil koordinat di sekolah melalui tombol GPS pada pengaturan lokasi agar validasi jarak sesuai lokasi sekolah.


## Alur LMS & Soal Pilihan Ganda (V8)
1. Admin membuat kelas di menu **Kelas & Jurusan**.
2. Admin menambahkan mata pelajaran melalui **Jadwal Pelajaran** (pilihan mata pelajaran tersimpan di daftar master).
3. Guru/admin membuka **Soal Pilihan Ganda** lalu membuat materi/kuis dengan judul, kelas, mata pelajaran, dan urutan materi.
4. Pada baris materi, pilih **Tambah soal**. Isi pertanyaan, pilihan A-D, dan kunci jawaban. Ulangi untuk setiap pertanyaan.
5. Siswa masuk menggunakan akun yang terhubung dengan data siswa dan kelasnya, lalu membuka **Soal Pilihan Ganda**. Kuis hanya menampilkan materi untuk kelas siswa.
6. Siswa mengirim jawaban. Nilai dihitung otomatis dari kunci jawaban. Nilai di bawah 60 berarti **Remidi**; nilai minimal 60 berarti **Lanjut** dan materi berikutnya terbuka.
7. Guru, admin TU, dan superadmin melihat tabel **Monitoring hasil siswa** pada halaman Soal Pilihan Ganda. Tabel mencatat nilai, status lanjut/remidi, total percobaan, dan jumlah percobaan bernilai di bawah 60.
8. Jika daftar kelas atau mata pelajaran belum muncul, isi dahulu menu **Kelas & Jurusan** dan **Jadwal Pelajaran**. Menu master terpisah tidak perlu dipakai untuk membuat kuis.


## Sinkronisasi kelas/jurusan LMS (V10)
- Data kelas dan jurusan pada formulir LMS & Materi diambil langsung dari menu Kelas & Jurusan.
- Nilai yang disimpan sebagai kunci kelas menggunakan nama kelas kanonis (`classes.name`), sama dengan data kelas siswa.
- Soal Pilihan Ganda mengambil kelas dari materi LMS sehingga kuis terikat ke kelas yang sama.
- Saat aplikasi dibuka, migrasi ringan menormalkan data lama yang menyimpan label gabungan seperti `X RPL` menjadi nama kelas `X` jika cocok dengan tabel Kelas & Jurusan.


## Hak Akses Fitur per Peran
- Superadmin membuka menu **Hak Akses Fitur per Peran**.
- Centang fitur yang diperbolehkan untuk Guru, Staf, Guru BK, dan Bendahara, lalu tekan Simpan.
- Matriks disimpan dalam tabel `role_permissions`; tabel dibuat otomatis saat `auto_setup` aktif.
- Akses diperiksa pada menu dan saat membuka halaman modul langsung. Superadmin selalu memiliki akses penuh.


## Pembaruan sistem bank soal dan remidi per mata pelajaran
- Guru/admin menambahkan setiap judul materi LMS & Materi ke bank soal, lalu menambah banyak soal pilihan ganda pada judul tersebut.
- Siswa tidak mengerjakan kuis terpisah untuk setiap judul materi. Portal siswa menggabungkan seluruh soal dari semua judul yang memiliki kelas dan mata pelajaran yang sama menjadi satu latihan mata pelajaran.
- Pertanyaan dan urutan pilihan jawaban diacak saat latihan dimulai.
- Nilai dihitung dari jumlah jawaban benar. Nilai minimal lulus adalah 60; di bawah 60 berstatus remidi dan siswa dapat mengulang seluruh kumpulan soal mata pelajaran tersebut.
- Nilai terbaik dan status lulus disimpan per siswa, kelas, dan mata pelajaran. Riwayat percobaan serta jumlah remidi (<60) tersedia di monitoring guru/admin.
- Tabel `subject_quiz_attempts` dan `subject_quiz_progress` dibuat otomatis oleh `quiz.php` saat pertama kali dibuka. Tabel lama tidak dihapus agar riwayat versi sebelumnya tidak ikut terhapus.

### Alur singkat guru
1. Pastikan kelas dan mata pelajaran tersedia pada Kelas & Jurusan / Jadwal Pelajaran.
2. Buat banyak judul di LMS & Materi untuk kelas dan mata pelajaran yang sama.
3. Buka Bank Soal & Remidi, tambahkan setiap judul materi ke bank soal.
4. Pada setiap judul, tambahkan pertanyaan, pilihan A-D, dan kunci jawaban. Semua soal akan digabungkan untuk siswa berdasarkan kelas + mata pelajaran.
5. Pantau nilai, jumlah percobaan, jumlah remidi, dan status siswa pada tabel Monitoring siswa dan remidi.

Catatan: uji terlebih dahulu pada salinan database. Perubahan ini menggunakan tabel hasil baru untuk pencatatan per mata pelajaran; data hasil kuis versi lama tetap tersimpan pada tabel lama dan tidak otomatis dikonversi.


## Pembaruan V12 — Master Mata Pelajaran dan Pengelompokan LMS
- Menu **Mata Pelajaran** menyediakan tambah, edit, dan hapus nama/kode mapel.
- Daftar mapel lama otomatis disalin ke master `subjects` dari LMS, tugas, ujian, nilai, dan bank soal saat migrasi berjalan.
- Form LMS & Materi menggunakan pilihan mata pelajaran dari master, bukan mengetik bebas.
- Daftar LMS & Materi ditampilkan dalam kelompok terpisah berdasarkan mata pelajaran; setiap kelompok berisi judul materi dari mapel tersebut.
- Mengedit nama mapel memperbarui nama mapel pada materi dan modul penilaian terkait. Menghapus mapel tidak menghapus isi materi; referensi mapel pada modul terkait dikosongkan.
- Hak menu Mata Pelajaran tersedia untuk superadmin, admin TU, dan operator.

## Perbaikan sesi formulir (CSRF)

Versi ini memakai cookie sesi khusus `LMSGREENSESSID`, atribut cookie `HttpOnly` dan `SameSite=Lax`, serta cache-control `no-store` untuk halaman PHP agar sesi LMS tidak bertabrakan dengan aplikasi PHP lain pada host yang sama dan formulir tidak dipulihkan dari cache usang. Buka LMS dengan URL/host yang sama dan HTTPS secara konsisten. Setelah mengunggah versi ini, masuk kembali jika diminta. Jika ada formulir yang sudah lama terbuka sebelum pembaruan, muat ulang formulir sebelum mengirim.
