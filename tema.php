<?php
// Aset tampilan per sekolah: ?f=css (app.css dengan warna/font sekolah) atau ?f=logo (logo dari Damartek).
// Alamat memuat versi tema, jadi aman disimpan lama di cache browser.
require_once __DIR__ . '/includes/bootstrap.php';
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
while (ob_get_level() > 0) ob_end_clean();
header_remove('Pragma');
$t = tenant_theme();
$f = (string)($_GET['f'] ?? '');
$etag = '"' . ($t['version'] ?? 'none') . '-' . $f . '"';
header('Cache-Control: private, max-age=31536000, immutable');
header_remove('Expires');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
if ($f === 'css') {
    header('Content-Type: text/css; charset=utf-8');
    if (!$t) { readfile(__DIR__ . '/assets/css/app.css'); exit; }
    echo theme_build_css($t);
    exit;
}
if ($f === 'logo' && !empty($t['logo']) && preg_match('#^data:(image/(?:png|jpeg|webp|gif));base64,(.+)$#', $t['logo'], $m)) {
    header('Content-Type: ' . $m[1]);
    echo base64_decode($m[2]);
    exit;
}
header('Cache-Control: no-store');
http_response_code(404);
