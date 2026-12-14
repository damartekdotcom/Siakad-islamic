# Analisis celah: Proposal SIAKAD Damartek vs source code sekolah

Sumber: "Proposal Pengembangan SIAKAD Damartek" (126 fitur) dibandingkan dengan isi `sekolah (1).zip` (versi 18 Okt 2026).

Keterangan status:
- **Ada** = sudah berjalan di kode, tidak dibuat ulang.
- **Sebagian** = tabel/halaman ada tetapi alurnya belum lengkap, dilengkapi.
- **Belum** = dibuat baru pada paket ini.
- **Thread tema** = dikerjakan thread "Buat desain berbeda tiap sekolah".
- **Ditunda** = butuh layanan pihak ketiga, khusus perguruan tinggi, atau keputusan Anda dulu (alasan di kolom catatan).

## A. Akademik dan Kurikulum
| No | Fitur | Status di kode lama | Tindakan |
|---|---|---|---|
| A01 | Tahun ajaran & semester | Belum (hanya teks di kelas) | Dibuat: menu Akademik > Periode, tandai aktif, tutup periode |
| A02 | Jenjang, jurusan | Sebagian (kelas + jurusan) | Cukup, tambah kolom tingkat kelas |
| A03 | Kelas/rombel | Sebagian (wali kelas ada) | Ditambah kapasitas + jumlah siswa |
| A04 | Master mapel | Sebagian (nama, kode) | Ditambah kategori + jam/minggu |
| A05 | Struktur kurikulum | Belum | Dibuat: mapel per kelas + jam + guru + KKM |
| A06 | Prasyarat mata kuliah | Khusus kampus | Ditunda (proposal untuk SD-SMA) |
| A07 | Penjadwalan otomatis | Belum | Dibuat: susun jadwal dari kurikulum (draf, bisa diedit) |
| A08 | Deteksi bentrok jadwal | Belum | Dibuat: guru/ruang/kelas ditolak saat simpan |
| A09 | Ruang & lab | Sebagian (teks ruang) | Dibuat: master ruang + kapasitas |
| A10 | Plotting guru | Sebagian (nama guru di jadwal) | Lewat kurikulum (guru per kelas-mapel) |
| A11 | Bobot nilai & KKM | Belum | Dibuat |
| A12 | Input nilai harian/tugas/UTS/UAS | Sebagian (tabel `grades`, tanpa form) | Dibuat: input per kelas per mapel |
| A13 | Nilai akhir otomatis | Belum | Dibuat |
| A14 | Konversi huruf/predikat | Belum | Dibuat (A/B/C/D, skala bisa diatur) |
| A15 | Cetak rapor | Belum | Dibuat: rapor siap cetak/PDF dari browser |
| A16 | Jurnal mengajar | Belum | Dibuat (sekaligus absensi per mapel) |
| A17 | Unggah silabus/RPP | Belum | Dibuat |
| A18 | Kenaikan kelas & kelulusan | Belum | Dibuat: proses massal + riwayat |
| A19 | Yudisium & wisuda | Khusus kampus | Ditunda; kelulusan sekolah lewat A18 |

## B. Kesiswaan
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| B01 | PPDB online | Sebagian (daftar akun, tabel PPDB tanpa form) | Dibuat: formulir publik + unggah berkas |
| B02 | Seleksi & verifikasi | Belum | Dibuat |
| B03 | Pengumuman hasil | Belum | Dibuat: cek hasil dengan nomor daftar |
| B04 | Biodata | Ada | — |
| B05 | Riwayat pendidikan | Belum | Dibuat |
| B06 | Data orang tua/wali | Sebagian (nama ayah/ibu) | Ditambah pekerjaan, HP, wali |
| B07 | Daftar ulang | Belum | Dibuat: pendaftar diterima → tagihan daftar ulang |
| B08 | Prestasi & pelanggaran | Sebagian (BK hanya daftar) | Dibuat dengan poin |
| B09 | Ekstrakurikuler | Sebagian (daftar saja) | Dibuat: pendaftaran anggota |
| B10-B11 | KRS & persetujuan dosen | Khusus kampus | Ditunda |
| B12 | Pindah kelas / mutasi | Belum | Dibuat dengan riwayat |
| B13 | Cuti & mengundurkan diri | Belum | Dibuat: pengajuan + persetujuan |
| B14 | Alumni & tracer study | Belum | Dibuat |
| B15 | Kartu pelajar QR | Belum | Dibuat |
| B16 | Surat keterangan aktif | Ada (template SKET di Arsip Surat) | — |

## C. Keuangan
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| C01 | Jenis pembayaran | Sebagian (tabel tanpa form) | Dibuat |
| C02 | Tagihan otomatis per periode | Belum | Dibuat |
| C03 | Bayar tunai | Belum | Dibuat |
| C04 | Virtual account | Butuh akun bank/payment gateway | Ditunda |
| C05 | Unggah bukti transfer | Belum | Dibuat + verifikasi bendahara |
| C06 | Kwitansi digital | Belum | Dibuat (cetak + kirim WhatsApp) |
| C07 | Potongan & beasiswa | Belum | Dibuat |
| C08 | Tunggakan & pengingat | Belum | Dibuat (notifikasi aplikasi + tautan WA) |
| C09-C12 | Kas harian, piutang, rekap, pengeluaran | Belum | Dibuat |
| C13 | Blokir rapor saat menunggak | Belum | Dibuat (bisa dimatikan) |

## D. Kepegawaian
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| D01 | Data guru + NIP/NUPTK | Sebagian | Ditambah NIP, NUPTK |
| D02 | Riwayat jabatan/pendidikan | Belum | Dibuat |
| D03 | Beban mengajar | Belum | Dibuat dari jadwal |
| D04 | Absensi guru (QR/manual) | Belum | Dibuat |
| D05 | Izin & cuti | Belum | Dibuat (2 tahap: admin TU → kepala sekolah) |
| D06 | Penilaian kinerja | Belum | Dibuat (indikator bisa diatur) |
| D07 | Dashboard guru | Belum | Dibuat |
| D08 | Wali kelas | Ada | — |
| D09 | Materi & tugas | Sebagian (materi ada, tugas hanya daftar) | Tugas dilengkapi |
| D10 | Penggajian | Opsional di proposal | Ditunda |

## E. Portal
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| E01-E03, E11 | Login peran, dashboard, jadwal, pengumuman | Ada | — |
| E04 | Rapor online | Sebagian | Lewat A15 |
| E05 | Absensi per mapel | Sebagian (harian) | Lewat jurnal mengajar |
| E06 | Tagihan | Sebagian (data semua siswa terlihat) | Dibatasi ke milik sendiri |
| E07 | Pengajuan surat online | Belum | Dibuat |
| E08 | Portal orang tua | Belum (tidak ada relasi ortu-anak) | Dibuat |
| E09 | Notifikasi aplikasi | Sebagian (admin saja) | Diperluas ke semua pengguna |
| E10 | WhatsApp/email | Belum | Tautan kirim WA (gateway otomatis ditunda) |
| E12 | Forum kelas | Belum | Dibuat |
| E13 | Pengumpulan tugas | Belum | Dibuat |
| E14 | Ubah profil & sandi | Sebagian (foto) | Ditambah ganti sandi |
| E15 | Kartu ujian QR | Belum | Dibuat |

## F. E-Learning & Ujian
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| F01-F06, F10 | Bank soal, CBT, acak, timer, nilai otomatis, kunci pindah tab, materi | Ada | — |
| F07 | Jadwal & kartu ujian | Sebagian | Kartu ujian lewat E15 |
| F08 | Daftar hadir ujian | Belum | Dibuat |
| F09 | Analisis per soal | Sebagian | Dibuat |

## G. Laporan
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| G01 | Dashboard pimpinan | Sebagian (4 angka) | Dibuat |
| G02 | Statistik siswa | Belum | Dibuat |
| G03 | Grafik kehadiran | Belum | Dibuat |
| G04-G05 | Format ekspor, Excel/PDF | Belum | Ekspor Excel (CSV) + cetak PDF |
| G06 | Laporan susun sendiri | Belum | Dibuat (pilih kolom + filter) |
| G07 | Filter tahun/semester/kelas | Belum | Dibuat |
| G08 | Nilai per kelas + peringkat | Belum | Lewat A13 |
| G09 | Ketidakhadiran | Belum | Dibuat |
| G10 | Log aktivitas | Sebagian (dicatat, tak bisa dilihat) | Dibuat halaman lihat |

## H. Sistem
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| H01, H02, H04, H07, H13 | Hak akses, multi-sekolah, sandi terenkripsi, responsif, HTTPS | Ada | — |
| H03 | Multi-tahun akademik | Belum | Lewat A01 |
| H05-H06 | Cadangan & pemulihan | Belum | Dibuat (harian otomatis + manual) |
| H08 | Mode gelap | — | Thread tema |
| H09 | Multi-bahasa | Belum | Ditunda (perlu terjemahan semua halaman) |
| H10 | Impor Excel | Belum | Dibuat (CSV dari Excel) |
| H11-H12 | API, SSO | Belum | Ditunda (perlu sistem tujuan) |
| H14 | Logo, kop, tanda tangan | Ada (Pengaturan + Arsip Surat) | — |
| H15 | Tema warna | — | Thread tema |

## J. Absensi siswa
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| J01 | Barcode/QR | Belum | Dibuat: pindai kartu pelajar dengan kamera |
| J02 | GPS | Ada (selfie + radius) | — |
| J03 | Kombinasi | Belum | Dibuat: pengaturan mode |
| J04 | Manual | Ada (hadir/sakit/alpa) | Ditambah status izin di rekap |
| J05 | Rekap per kelas & hari | Sebagian | Dibuat |
| J06 | Notifikasi ke ortu | Belum | Dibuat (aplikasi + tautan WA) |

## I. Kustomisasi
| No | Fitur | Status | Tindakan |
|---|---|---|---|
| I01, I10 | Modul aktif/nonaktif, logo/warna/domain | — | Thread tema |
| I02 | Istilah | Belum | Dibuat (kelas/rombel, siswa/peserta didik) |
| I03 | Field tambahan | Belum | Dibuat |
| I04 | Template rapor/kwitansi | Sebagian (surat) | Kop & teks kaki rapor/kwitansi bisa diatur |
| I05 | Alur persetujuan | Belum | Lewat D05 (2 tahap) |
| I06 | Rumus nilai | Belum | Lewat A11 (bobot + pembulatan) |
| I07 | Jenis & periode bayar | Belum | Lewat C01-C02 (bulanan/semester/sekali) |
| I08 | Peran & hak akses | Ada (Hak Akses Fitur) | Menu baru ikut didaftarkan |
| I09, I11, I12 | Integrasi, laporan khusus, fitur tambahan | Proses kerja | I11 lewat G06 |
