<?php
// Notifikasi di aplikasi untuk setiap pengguna (E09): tagihan, kehadiran, nilai, pengajuan, dll.
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
$me = (int)current_user()['id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = (string)($_POST['action'] ?? '');
    if ($a === 'read_all') $pdo->prepare('UPDATE user_notifications SET is_read=1 WHERE user_id=?')->execute([$me]);
    if ($a === 'clear') $pdo->prepare('DELETE FROM user_notifications WHERE user_id=? AND is_read=1')->execute([$me]);
    ap_go('notifikasi.php', 'Notifikasi diperbarui.');
}
if (!empty($_GET['open'])) {
    $st = $pdo->prepare('SELECT link FROM user_notifications WHERE id=? AND user_id=?'); $st->execute([(int)$_GET['open'], $me]); $link = (string)$st->fetchColumn();
    $pdo->prepare('UPDATE user_notifications SET is_read=1 WHERE id=? AND user_id=?')->execute([(int)$_GET['open'], $me]);
    redirect($link !== '' && preg_match('#^[a-z_\-]+\.php(\?.*)?$#', $link) ? $link : 'notifikasi.php');
}
$st = $pdo->prepare('SELECT * FROM user_notifications WHERE user_id=? ORDER BY id DESC LIMIT 200'); $st->execute([$me]); $rows = $st->fetchAll();
ap_page_start('Notifikasi Saya', 'PEMBERITAHUAN', 'Informasi tagihan, kehadiran, pengajuan, dan kegiatan yang terkait dengan akun Anda.');
echo ap_alerts(ap_flash(), ''); ?>
<section class="panel"><div class="panel-heading"><div><h2><?=count(array_filter($rows, fn($r) => !$r['is_read']))?> belum dibaca</h2></div>
<div class="ap-actions"><form method="post"><?=ap_csrf_field()?><button class="btn tiny" name="action" value="read_all">Tandai semua dibaca</button></form><form method="post" onsubmit="return confirm('Hapus notifikasi yang sudah dibaca?')"><?=ap_csrf_field()?><button class="btn tiny danger-btn" name="action" value="clear">Hapus yang sudah dibaca</button></form></div></div>
<?php if (!$rows): ?><div class="empty-state"><div class="empty-icon"><i class="fa-regular fa-bell"></i></div><strong>Belum ada notifikasi</strong></div><?php endif; ?>
<?php foreach ($rows as $r): ?><a class="ap-notif <?=$r['is_read'] ? '' : 'unread'?>" href="notifikasi.php?open=<?=(int)$r['id']?>" style="text-decoration:none;color:inherit"><div><strong><?=e($r['title'])?></strong><p class="muted" style="margin:2px 0"><?=e($r['body'])?></p><small class="muted"><?=e(date('d/m/Y H:i', strtotime($r['created_at'])))?></small></div></a><?php endforeach; ?></section>
<?php ap_page_end();
