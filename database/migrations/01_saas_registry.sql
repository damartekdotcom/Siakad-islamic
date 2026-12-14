-- Jalankan di database aplikasi Siakad (phpMyAdmin > tab SQL).
-- Aman dijalankan berulang: hanya membuat tabel bila belum ada, tidak mengubah data lama.
-- Tabel ini juga dibuat otomatis oleh aplikasi; file ini untuk yang ingin menyiapkannya manual.

-- Daftar sekolah penyewa dan riwayat pembayaran langganan (dipakai Siakad & panel Damartek).

CREATE TABLE IF NOT EXISTS saas_tenants (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL UNIQUE,
    name VARCHAR(190) NOT NULL,
    domain VARCHAR(190) NULL UNIQUE,
    table_prefix VARCHAR(20) NOT NULL DEFAULT '',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('trial','active','suspended') NOT NULL DEFAULT 'active',
    plan VARCHAR(60) NULL,
    price DECIMAL(14,2) NULL,
    starts_at DATE NULL,
    ends_at DATE NULL,
    grace_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
    contact_name VARCHAR(150) NULL,
    contact_phone VARCHAR(40) NULL,
    contact_email VARCHAR(190) NULL,
    admin_username VARCHAR(80) NULL,
    admin_password_hash VARCHAR(255) NULL,
    provisioned_at DATETIME NULL,
    last_seen_at DATETIME NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saas_payments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    paid_at DATE NULL,
    method VARCHAR(60) NULL,
    note VARCHAR(255) NULL,
    created_by VARCHAR(150) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_saas_payments_tenant (tenant_id, period_end),
    CONSTRAINT saas_fk_payments_tenant FOREIGN KEY (tenant_id) REFERENCES saas_tenants(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catat sekolah yang sudah berjalan sekarang sebagai sekolah utama (tabel lama tanpa awalan).
INSERT INTO saas_tenants (slug, name, table_prefix, is_default, status, provisioned_at)
SELECT 'utama', 'Sekolah Utama', '', 1, 'active', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM saas_tenants WHERE is_default = 1);
