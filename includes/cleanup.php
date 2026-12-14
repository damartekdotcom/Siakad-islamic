<?php
declare(strict_types=1);

// Pembersihan otomatis file unggahan yang sudah tidak dipakai (tidak direferensikan database).
// Aman: hanya menyentuh folder unggahan yang terdaftar di bawah, hanya berkas yang tidak ditemukan
// di kolom database terkait, dan hanya berkas yang lebih tua dari CLEANUP_MIN_AGE (agar unggahan
// yang sedang berlangsung tidak ikut terhapus). Bila query sebuah folder gagal, folder itu dilewati.

const CLEANUP_MIN_AGE = 3600;          // detik: berkas lebih baru dari 1 jam tidak disentuh
const CLEANUP_INTERVAL = 86400;        // jalan otomatis paling sering sekali sehari

/** Folder unggahan => [query yang mengembalikan path yang masih dipakai, prefix path di database]. */
function cleanup_targets(): array {
    return [
        'assets/uploads/avatars' => [["SELECT photo_path FROM users"], 'assets/uploads/avatars/'],
        'assets/uploads/school' => [["SELECT school_logo FROM school_settings"], 'assets/uploads/school/'],
        'assets/uploads/materials' => [["SELECT image_path FROM materials", "SELECT file_path FROM materials"], 'assets/uploads/materials/'],
        'assets/uploads/attendance' => [["SELECT check_in_photo FROM attendance", "SELECT check_out_photo FROM attendance"], 'assets/uploads/attendance/'],
        'assets/uploads/letters' => [["SELECT signature_path FROM letter_signatories"], 'assets/uploads/letters/'],
        'assets/uploads/cbt' => [["SELECT image_path FROM cbt_questions"], 'assets/uploads/cbt/'],
        'storage/letters' => [["SELECT file_path FROM letters"], ''],
    ];
}

/**
 * Cari (dan hapus bila $delete) berkas yatim. Mengembalikan ringkasan per folder.
 * @return array{folders: array<string, array{scanned:int, orphans: list<array{name:string,size:int,mtime:int}>, deleted:int, skipped:?string}>, deleted:int, bytes:int}
 */
function cleanup_orphan_uploads(PDO $pdo, bool $delete): array {
    $root = dirname(__DIR__);
    $result = ['folders' => [], 'deleted' => 0, 'bytes' => 0];
    foreach (cleanup_targets() as $dir => [$queries, $prefix]) {
        $info = ['scanned' => 0, 'orphans' => [], 'deleted' => 0, 'skipped' => null];
        $abs = $root . '/' . $dir;
        if (!is_dir($abs)) { $info['skipped'] = 'folder belum ada'; $result['folders'][$dir] = $info; continue; }
        $used = [];
        try {
            // Folder unggahan dipakai bersama semua sekolah penyewa: berkas dianggap terpakai bila dirujuk sekolah mana pun.
            $prefixes = $pdo instanceof TenantPDO ? tenant_all_prefixes($pdo) : [''];
            foreach ($queries as $sql) foreach ($prefixes as $px) {
                $rows = $pdo instanceof TenantPDO ? $pdo->queryForPrefix($sql, $px) : $pdo->query($sql);
                foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $p) {
                    $p = (string)$p;
                    if ($p === '') continue;
                    $used[basename($p)] = true;   // cukup nama berkas; nama berkas selalu acak & unik
                }
            }
        } catch (Throwable $e) {
            // Tabel/kolom belum ada atau error: jangan hapus apa pun di folder ini.
            $info['skipped'] = 'data database tidak dapat dibaca';
            $result['folders'][$dir] = $info; continue;
        }
        foreach (new DirectoryIterator($abs) as $f) {
            if (!$f->isFile() || $f->isLink()) continue;
            $name = $f->getFilename();
            if ($name[0] === '.' || in_array(strtolower($name), ['index.html', 'index.php', 'web.config'], true)) continue;
            if (!preg_match('/\.(jpe?g|png|webp|gif|pdf)$/i', $name)) continue;
            $info['scanned']++;
            if (isset($used[$name]) || $f->getMTime() > time() - CLEANUP_MIN_AGE) continue;
            $size = $f->getSize();   // baca sebelum dihapus; setelah unlink stat berkas gagal
            $info['orphans'][] = ['name' => $name, 'size' => $size, 'mtime' => $f->getMTime()];
            if ($delete && @unlink($f->getPathname())) { $info['deleted']++; $result['deleted']++; $result['bytes'] += $size; }
        }
        $result['folders'][$dir] = $info;
    }
    return $result;
}

/** Dipanggil dari bootstrap: jalankan pembersihan paling sering sekali sehari. */
function cleanup_maybe_run(PDO $pdo): void {
    $marker = dirname(__DIR__) . '/storage/.last_cleanup';
    if (is_file($marker) && filemtime($marker) > time() - CLEANUP_INTERVAL) return;
    $dir = dirname($marker);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return;
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    // Tulis marker dulu supaya request bersamaan tidak ikut menjalankan.
    if (@file_put_contents($marker, (string)time()) === false) return;
    try {
        $r = cleanup_orphan_uploads($pdo, true);
        if ($r['deleted'] > 0) audit_log($pdo, 'uploads_cleanup_auto', $r['deleted'] . ' berkas dihapus (' . round($r['bytes'] / 1024) . ' KB)');
    } catch (Throwable $e) {}
}

/** Hapus satu berkas unggahan publik saat diganti/dihapus. Hanya di dalam assets/uploads/. */
function delete_public_upload(?string $path): void {
    $path = (string)$path;
    if ($path === '' || !str_starts_with($path, 'assets/uploads/') || str_contains($path, '..')) return;
    $f = dirname(__DIR__) . '/' . $path;
    if (is_file($f)) @unlink($f);
}
