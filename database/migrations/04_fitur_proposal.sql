-- SIAKAD: tabel & kolom untuk fitur proposal (skema versi 3).
-- OPSIONAL: aplikasi membuat semua ini otomatis saat pertama dibuka setelah update.
-- Jalankan di phpMyAdmin (database Siakad) hanya bila ingin membuat tabel sebelum aplikasi dibuka.
-- Hanya untuk sekolah utama (tanpa awalan). Sekolah lain (t2_, t3_, ...) dibuat otomatis oleh aplikasi.
-- ADD COLUMN IF NOT EXISTS membutuhkan MariaDB 10.0+ (standar cPanel).

CREATE TABLE IF NOT EXISTS ap_settings (setting_key VARCHAR(60) NOT NULL PRIMARY KEY, setting_value TEXT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS academic_periods (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, academic_year VARCHAR(20) NOT NULL, semester ENUM('Ganjil','Genap') NOT NULL DEFAULT 'Ganjil', start_date DATE NULL, end_date DATE NULL, is_active TINYINT(1) NOT NULL DEFAULT 0, is_closed TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_period (academic_year, semester)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rooms (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL, room_type VARCHAR(40) NULL, capacity INT UNSIGNED NULL, notes VARCHAR(255) NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_room_name (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS curriculum (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, class_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, teacher_id INT UNSIGNED NULL, hours_per_week TINYINT UNSIGNED NOT NULL DEFAULT 2, kkm DECIMAL(5,2) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_curriculum (class_id, subject_id), KEY idx_curriculum_teacher (teacher_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grade_scores (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, kind ENUM('harian','tugas','uts','uas') NOT NULL, seq TINYINT UNSIGNED NOT NULL DEFAULT 1, score DECIMAL(5,2) NOT NULL, entered_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_grade_score (period_id, student_id, subject_id, kind, seq), KEY idx_grade_scores_subject (period_id, subject_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_notes (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, homeroom_note TEXT NULL, decision VARCHAR(60) NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_report_note (period_id, student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teaching_journals (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, period_id INT UNSIGNED NULL, journal_date DATE NOT NULL, class_id INT UNSIGNED NOT NULL, subject_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, meeting_no SMALLINT UNSIGNED NULL, topic VARCHAR(255) NOT NULL, notes TEXT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_journal_class (class_id, journal_date), KEY idx_journal_user (user_id, journal_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS journal_absences (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, status ENUM('izin','sakit','alpa','terlambat') NOT NULL DEFAULT 'alpa', UNIQUE KEY uq_journal_absence (journal_id, student_id), KEY idx_journal_absence_student (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teaching_docs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, subject_id INT UNSIGNED NULL, class_id INT UNSIGNED NULL, doc_type VARCHAR(30) NOT NULL DEFAULT 'RPP', title VARCHAR(200) NOT NULL, file_path VARCHAR(255) NULL, file_name VARCHAR(200) NULL, link_url VARCHAR(500) NULL, uploaded_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_history (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, event_type VARCHAR(30) NOT NULL, from_class VARCHAR(100) NULL, to_class VARCHAR(100) NULL, event_date DATE NOT NULL, notes VARCHAR(255) NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_student_history (student_id, event_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_records (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, record_type ENUM('prestasi','pelanggaran') NOT NULL, record_date DATE NOT NULL, title VARCHAR(200) NOT NULL, level_category VARCHAR(80) NULL, points INT NOT NULL DEFAULT 0, notes TEXT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_student_records (student_id, record_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_education (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, level VARCHAR(30) NOT NULL, school_name VARCHAR(190) NOT NULL, year_in SMALLINT UNSIGNED NULL, year_out SMALLINT UNSIGNED NULL, notes VARCHAR(255) NULL, KEY idx_student_education (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_field_defs (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, label VARCHAR(80) NOT NULL, field_type ENUM('text','number','date','select') NOT NULL DEFAULT 'text', options VARCHAR(500) NULL, sort_order SMALLINT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_field_values (student_id INT UNSIGNED NOT NULL, field_id INT UNSIGNED NOT NULL, value VARCHAR(500) NULL, PRIMARY KEY (student_id, field_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_leaves (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, leave_type ENUM('cuti','mengundurkan_diri') NOT NULL, reason TEXT NOT NULL, start_date DATE NULL, end_date DATE NULL, status ENUM('diajukan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan', decision_note VARCHAR(255) NULL, submitted_by INT UNSIGNED NULL, decided_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL, KEY idx_student_leaves (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alumni_tracer (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, graduation_year SMALLINT UNSIGNED NULL, activity ENUM('kuliah','kerja','wirausaha','mondok','lainnya') NULL, institution VARCHAR(190) NULL, phone VARCHAR(30) NULL, notes VARCHAR(255) NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uq_alumni_student (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parent_students (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, relation VARCHAR(30) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_parent_student (user_id, student_id), KEY idx_parent_student_student (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS extracurricular_members (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, extracurricular_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, status ENUM('diajukan','aktif','keluar') NOT NULL DEFAULT 'diajukan', role_name VARCHAR(60) NULL, joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_ekskul_member (extracurricular_id, student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admission_files (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, admission_id BIGINT UNSIGNED NOT NULL, label VARCHAR(80) NOT NULL, file_path VARCHAR(255) NOT NULL, mime VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_admission_files (admission_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fee_discounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, student_id INT UNSIGNED NULL, class_id INT UNSIGNED NULL, fee_type_id INT UNSIGNED NULL, discount_kind ENUM('persen','nominal') NOT NULL DEFAULT 'persen', discount_value DECIMAL(14,2) NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, expense_date DATE NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(255) NULL, amount DECIMAL(14,2) NOT NULL, created_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_expenses_date (expense_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_attendance (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, attendance_date DATE NOT NULL, check_in TIME NULL, check_out TIME NULL, status ENUM('hadir','terlambat','izin','sakit','cuti','alpa','dinas') NOT NULL DEFAULT 'hadir', method VARCHAR(10) NOT NULL DEFAULT 'manual', notes VARCHAR(255) NULL, recorded_by INT UNSIGNED NULL, UNIQUE KEY uq_staff_attendance (teacher_id, attendance_date)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_leaves (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, leave_type VARCHAR(30) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, reason TEXT NOT NULL, status ENUM('diajukan','disetujui_atasan','disetujui','ditolak') NOT NULL DEFAULT 'diajukan', step1_by INT UNSIGNED NULL, step1_at DATETIME NULL, step2_by INT UNSIGNED NULL, step2_at DATETIME NULL, decision_note VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_staff_leaves (teacher_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_history (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, history_type ENUM('jabatan','pendidikan','pelatihan','sertifikasi') NOT NULL, title VARCHAR(190) NOT NULL, institution VARCHAR(190) NULL, year_start SMALLINT UNSIGNED NULL, year_end SMALLINT UNSIGNED NULL, notes VARCHAR(255) NULL, KEY idx_staff_history (teacher_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_appraisals (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, teacher_id INT UNSIGNED NOT NULL, period_id INT UNSIGNED NULL, scores_json TEXT NOT NULL, total DECIMAL(5,2) NOT NULL, notes TEXT NULL, assessed_by INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_staff_appraisals (teacher_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assignment_submissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, assignment_id INT UNSIGNED NOT NULL, student_id INT UNSIGNED NOT NULL, answer_text TEXT NULL, link_url VARCHAR(500) NULL, file_path VARCHAR(255) NULL, file_name VARCHAR(200) NULL, submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, score DECIMAL(5,2) NULL, feedback VARCHAR(500) NULL, graded_by INT UNSIGNED NULL, UNIQUE KEY uq_assignment_submission (assignment_id, student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS forum_posts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, class_id INT UNSIGNED NOT NULL, parent_id BIGINT UNSIGNED NULL, user_id INT UNSIGNED NULL, title VARCHAR(200) NULL, body TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_forum_class (class_id, parent_id, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS letter_requests (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL, requested_by INT UNSIGNED NULL, template_id INT UNSIGNED NULL, purpose VARCHAR(255) NOT NULL, status ENUM('diajukan','diproses','selesai','ditolak') NOT NULL DEFAULT 'diajukan', letter_id BIGINT UNSIGNED NULL, admin_note VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_letter_requests (student_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_notifications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NOT NULL, title VARCHAR(190) NOT NULL, body TEXT NULL, link VARCHAR(255) NULL, is_read TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_user_notifications (user_id, is_read, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `classes`
  ADD COLUMN IF NOT EXISTS `grade_level` VARCHAR(10) NULL,
  ADD COLUMN IF NOT EXISTS `capacity` INT UNSIGNED NULL;

ALTER TABLE `subjects`
  ADD COLUMN IF NOT EXISTS `category` VARCHAR(60) NULL,
  ADD COLUMN IF NOT EXISTS `hours_per_week` TINYINT UNSIGNED NULL;

ALTER TABLE `students`
  ADD COLUMN IF NOT EXISTS `father_job` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `father_phone` VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS `mother_job` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `mother_phone` VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS `guardian_name` VARCHAR(150) NULL,
  ADD COLUMN IF NOT EXISTS `guardian_relation` VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS `guardian_job` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `guardian_phone` VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS `card_token` CHAR(24) NULL,
  ADD COLUMN IF NOT EXISTS `entry_year` SMALLINT UNSIGNED NULL;

ALTER TABLE `teachers`
  ADD COLUMN IF NOT EXISTS `nip` VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS `nuptk` VARCHAR(30) NULL,
  ADD COLUMN IF NOT EXISTS `position` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `card_token` CHAR(24) NULL;

ALTER TABLE `attendance`
  ADD COLUMN IF NOT EXISTS `method` VARCHAR(10) NULL,
  ADD COLUMN IF NOT EXISTS `qr_at` DATETIME NULL,
  ADD COLUMN IF NOT EXISTS `parent_notified_at` DATETIME NULL;

ALTER TABLE `admissions`
  ADD COLUMN IF NOT EXISTS `email` VARCHAR(190) NULL,
  ADD COLUMN IF NOT EXISTS `gender` ENUM('L','P') NULL,
  ADD COLUMN IF NOT EXISTS `birth_place` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `birth_date` DATE NULL,
  ADD COLUMN IF NOT EXISTS `address` TEXT NULL,
  ADD COLUMN IF NOT EXISTS `parent_name` VARCHAR(150) NULL,
  ADD COLUMN IF NOT EXISTS `target_class` VARCHAR(100) NULL,
  ADD COLUMN IF NOT EXISTS `academic_year` VARCHAR(20) NULL,
  ADD COLUMN IF NOT EXISTS `check_code` CHAR(8) NULL,
  ADD COLUMN IF NOT EXISTS `verify_note` VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS `announced` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `student_id` INT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS `invoice_id` BIGINT UNSIGNED NULL;

ALTER TABLE `invoices`
  ADD COLUMN IF NOT EXISTS `period_label` VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS `discount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `notes` VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS `last_reminder_at` DATETIME NULL;

ALTER TABLE `payments`
  ADD COLUMN IF NOT EXISTS `receipt_no` VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS `proof_path` VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS `status` ENUM('verified','pending','rejected') NOT NULL DEFAULT 'verified',
  ADD COLUMN IF NOT EXISTS `note` VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS `submitted_by` INT UNSIGNED NULL;

ALTER TABLE `fee_types`
  ADD COLUMN IF NOT EXISTS `description` VARCHAR(255) NULL;

ALTER TABLE `assignments`
  ADD COLUMN IF NOT EXISTS `max_score` DECIMAL(5,2) NOT NULL DEFAULT 100,
  ADD COLUMN IF NOT EXISTS `link_url` VARCHAR(500) NULL;

ALTER TABLE `payments` MODIFY `method` ENUM('tunai','transfer','tabungan','va','lainnya') NOT NULL DEFAULT 'tunai';

INSERT IGNORE INTO ap_settings (setting_key, setting_value) VALUES ('schema_version', '3');
-- Periode akademik pertama dibuat otomatis oleh aplikasi dari tahun ajaran kelas.
