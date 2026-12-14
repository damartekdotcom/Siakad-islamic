<?php
declare(strict_types=1);

// Cadangan & pemulihan data per sekolah (H05/H06). Hanya tabel milik sekolah aktif (awalan t{id}_ atau tanpa awalan
// untuk sekolah utama). Berkas: storage/ap/backup/{sekolah}/*.sql.gz (folder storage tertutup dari akses web).

const AP_BACKUP_DELIM = "\n-- ;;\n";

function ap_backup_dir(PDO $pdo): string {
    $px = ($pdo instanceof TenantPDO) ? $pdo->tablePrefix : '';
    return AP_STORAGE . '/backup/' . ($px !== '' ? rtrim($px, '_') : 'utama');
}
function ap_backup_list(PDO $pdo): array {
    $out = [];
    foreach (glob(ap_backup_dir($pdo) . '/*.sql.gz') ?: [] as $f) $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}
/** Tabel sekolah aktif yang benar-benar ada di database: [nama tanpa awalan => nama asli]. */
function ap_backup_tables(TenantPDO $pdo): array {
    $px = $pdo->tablePrefix; $out = [];
    $st = $pdo->rawPrepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    foreach (tenant_tables() as $t) { $st->execute([$px . $t]); if ($st->fetchColumn()) $out[$t] = $px . $t; }
    return $out;
}
function ap_backup_create(TenantPDO $pdo, string $label = 'manual'): string {
    @set_time_limit(600);
    $dir = ap_backup_dir($pdo);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Folder cadangan tidak dapat dibuat.');
    $file = $dir . '/' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9]+/', '', strtolower($label)) . '.sql.gz';
    $gz = gzopen($file, 'wb6'); if (!$gz) throw new RuntimeException('Berkas cadangan tidak dapat ditulis.');
    $px = $pdo->tablePrefix;
    $strip = fn(string $sql) => $px === '' ? $sql : str_replace('`' . $px, '`', $sql);
    gzwrite($gz, "-- Cadangan Siakad\n-- prefix: [{$px}]\n-- dibuat: " . date('Y-m-d H:i:s') . "\n-- label: {$label}\n" . 'SET FOREIGN_KEY_CHECKS=0' . AP_BACKUP_DELIM);
    foreach (ap_backup_tables($pdo) as $base => $real) {
        $create = $pdo->rawQuery("SHOW CREATE TABLE `{$real}`")->fetch(PDO::FETCH_NUM)[1];
        gzwrite($gz, "DROP TABLE IF EXISTS `{$base}`" . AP_BACKUP_DELIM . $strip($create) . AP_BACKUP_DELIM);
        $rows = $pdo->rawQuery("SELECT * FROM `{$real}`"); $batch = []; $cols = null;
        while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
            $cols ??= '(`' . implode('`,`', array_keys($r)) . '`)';
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ')';
            if (count($batch) >= 200) { gzwrite($gz, "INSERT INTO `{$base}` {$cols} VALUES " . implode(',', $batch) . AP_BACKUP_DELIM); $batch = []; }
        }
        if ($batch) gzwrite($gz, "INSERT INTO `{$base}` {$cols} VALUES " . implode(',', $batch) . AP_BACKUP_DELIM);
    }
    gzwrite($gz, 'SET FOREIGN_KEY_CHECKS=1' . AP_BACKUP_DELIM);
    gzclose($gz);
    return basename($file);
}
function ap_backup_prune(PDO $pdo): void {
    $keep = max(3, (int)ap_setting('backup_keep')); $auto = array_values(array_filter(ap_backup_list($pdo), fn($b) => str_contains($b['name'], 'otomatis')));
    foreach (array_slice($auto, $keep) as $b) @unlink(ap_backup_dir($pdo) . '/' . $b['name']);
}
/** Pulihkan dari berkas cadangan sekolah ini. Membuat cadangan pengaman lebih dulu. */
function ap_backup_restore(TenantPDO $pdo, string $path): int {
    @set_time_limit(900);
    $sql = (string)@file_get_contents('compress.zlib://' . $path);
    if (!str_starts_with($sql, '-- Cadangan Siakad')) throw new RuntimeException('Berkas bukan cadangan Siakad.');
    if (!preg_match('/-- prefix: \[([a-z0-9_]*)\]/', $sql, $m) || $m[1] !== $pdo->tablePrefix) throw new RuntimeException('Cadangan ini milik sekolah lain dan tidak dapat dipulihkan di sini.');
    $n = 0;
    foreach (explode(AP_BACKUP_DELIM, $sql) as $stmt) {
        $stmt = trim(preg_replace('/^(--[^\n]*\n)+/', '', $stmt) ?? '');
        if ($stmt === '') continue;
        // Data INSERT dijalankan mentah (hanya nama tabelnya diberi awalan) agar isi teks tidak ikut diubah.
        if (preg_match('/^INSERT INTO `([a-z0-9_]+)`/', $stmt, $m)) {
            if (!in_array($m[1], tenant_tables(), true)) continue;
            $pdo->rawQuery('INSERT INTO `' . $pdo->tablePrefix . $m[1] . '`' . substr($stmt, strlen($m[0])));
        } elseif (preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|SET FOREIGN_KEY_CHECKS)/', $stmt)) {
            $pdo->exec($stmt);
        } else continue;
        $n++;
    }
    return $n;
}
