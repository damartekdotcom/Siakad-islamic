-- Jalankan di database aplikasi Siakad (phpMyAdmin > tab SQL).
-- Aman dijalankan berulang: hanya membuat tabel bila belum ada, tidak mengubah data lama.
-- Tabel ini juga dibuat otomatis oleh aplikasi; file ini untuk yang ingin menyiapkannya manual.

-- Tabel Mutabaah Yaumiyah, laporan ke guru, dan hafalan untuk sekolah utama.
-- Sekolah penyewa baru tidak perlu file ini: tabelnya (berawalan t{id}_) dibuat otomatis.

CREATE TABLE IF NOT EXISTS ibadah_daily (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    log_date DATE NOT NULL,
    shalat TEXT NULL,
    dhuha TINYINT UNSIGNED NOT NULL DEFAULT 0,
    tahajud TINYINT UNSIGNED NOT NULL DEFAULT 0,
    witir TINYINT UNSIGNED NOT NULL DEFAULT 0,
    puasa TINYINT(1) NOT NULL DEFAULT 0,
    puasa_jenis VARCHAR(60) NULL,
    tilawah_pages SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    tilawah_position VARCHAR(120) NULL,
    dzikir_count INT UNSIGNED NOT NULL DEFAULT 0,
    dzikir_pagi TINYINT(1) NOT NULL DEFAULT 0,
    dzikir_petang TINYINT(1) NOT NULL DEFAULT 0,
    sedekah SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    shalawat INT UNSIGNED NOT NULL DEFAULT 0,
    kajian_online TINYINT UNSIGNED NOT NULL DEFAULT 0,
    kajian_offline TINYINT UNSIGNED NOT NULL DEFAULT 0,
    amalan_lain TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ibadah_daily (student_id, log_date),
    CONSTRAINT fk_ibadah_daily_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ibadah_custom_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ibadah_items_student (student_id, is_active),
    CONSTRAINT fk_ibadah_items_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ibadah_reports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    teacher_user_id INT UNSIGNED NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    summary MEDIUMTEXT NULL,
    student_note TEXT NULL,
    status ENUM('dikirim','dilihat') NOT NULL DEFAULT 'dikirim',
    teacher_note TEXT NULL,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    INDEX idx_ibadah_reports_teacher (teacher_user_id, status),
    INDEX idx_ibadah_reports_student (student_id, submitted_at),
    CONSTRAINT fk_ibadah_reports_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    CONSTRAINT fk_ibadah_reports_teacher FOREIGN KEY (teacher_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hafalan_records (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    record_date DATE NOT NULL,
    jenis ENUM('ziyadah','murajaah') NOT NULL DEFAULT 'ziyadah',
    surah_no TINYINT UNSIGNED NOT NULL,
    ayat_from SMALLINT UNSIGNED NOT NULL,
    ayat_to SMALLINT UNSIGNED NOT NULL,
    juz TINYINT UNSIGNED NULL,
    page_from SMALLINT UNSIGNED NULL,
    page_to SMALLINT UNSIGNED NULL,
    kelancaran ENUM('lancar','cukup','mengulang') NULL,
    note VARCHAR(255) NULL,
    status ENUM('menunggu','diterima','ditolak') NOT NULL DEFAULT 'menunggu',
    created_by INT UNSIGNED NULL,
    verified_by INT UNSIGNED NULL,
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hafalan_student (student_id, status, record_date),
    CONSTRAINT fk_hafalan_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
