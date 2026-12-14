-- Pembaruan Sekolah Pintar: biodata siswa (tempat lahir, golongan darah, nama ayah, nama ibu).
-- Jenis kelamin (gender) dan tanggal lahir (birth_date) sudah ada di tabel siswa.
-- TIDAK WAJIB dijalankan: aplikasi menambahkan kolom ini otomatis saat portal dibuka.
-- Bila ingin menjalankan manual lewat phpMyAdmin (MariaDB), aman dijalankan berulang kali.

-- Sekolah utama
ALTER TABLE `students`
  ADD COLUMN IF NOT EXISTS `birth_place` VARCHAR(100) NULL AFTER `gender`,
  ADD COLUMN IF NOT EXISTS `blood_type` VARCHAR(3) NULL AFTER `birth_date`,
  ADD COLUMN IF NOT EXISTS `father_name` VARCHAR(150) NULL AFTER `class_id`,
  ADD COLUMN IF NOT EXISTS `mother_name` VARCHAR(150) NULL AFTER `father_name`;

-- SMK Green Putra Medika (awalan t3_)
ALTER TABLE `t3_students`
  ADD COLUMN IF NOT EXISTS `birth_place` VARCHAR(100) NULL AFTER `gender`,
  ADD COLUMN IF NOT EXISTS `blood_type` VARCHAR(3) NULL AFTER `birth_date`,
  ADD COLUMN IF NOT EXISTS `father_name` VARCHAR(150) NULL AFTER `class_id`,
  ADD COLUMN IF NOT EXISTS `mother_name` VARCHAR(150) NULL AFTER `father_name`;

-- PONPES DARUSALLAM (awalan t4_)
ALTER TABLE `t4_students`
  ADD COLUMN IF NOT EXISTS `birth_place` VARCHAR(100) NULL AFTER `gender`,
  ADD COLUMN IF NOT EXISTS `blood_type` VARCHAR(3) NULL AFTER `birth_date`,
  ADD COLUMN IF NOT EXISTS `father_name` VARCHAR(150) NULL AFTER `class_id`,
  ADD COLUMN IF NOT EXISTS `mother_name` VARCHAR(150) NULL AFTER `father_name`;
