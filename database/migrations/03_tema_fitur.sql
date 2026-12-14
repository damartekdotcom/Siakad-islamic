-- Tampilan & fitur per sekolah (opsional: kolom ini juga dibuat otomatis saat panel/portal pertama dibuka).
-- Jalankan di database SIAKAD (yang berisi tabel saas_tenants), bukan database Damartek.
-- Bila muncul "Duplicate column name", berarti kolom sudah ada: abaikan.
ALTER TABLE saas_tenants ADD COLUMN theme_json MEDIUMTEXT NULL;
ALTER TABLE saas_tenants ADD COLUMN features_json TEXT NULL;

-- Kembalikan satu sekolah ke tampilan bawaan & semua fitur aktif (ganti 'smkgreen' dengan alamat portalnya):
-- UPDATE saas_tenants SET theme_json = NULL, features_json = NULL WHERE slug = 'smkgreen';
