<?php
// Forum diskusi kelas (E12): tanya jawab per kelas antara siswa dan guru.
require_once __DIR__ . '/includes/bootstrap.php';
require_role(['super_admin','admin_tu','guru','siswa']);
require_feature_access('forum');

$isStaff = has_role(['super_admin','admin_tu','guru']);
$me = (int)current_user()['id'];
$error = ''; $success = ap_flash();
$classes = ap_classes($pdo);
if ($isStaff) { $cid = (int)($_GET['class_id'] ?? $_POST['class_id'] ?? ($classes[0]['id'] ?? 0)); }
else { $stu = student_for_user($pdo, current_user()); $cid = (int)($stu['class_id'] ?? 0); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        $action = (string)($_POST['action'] ?? '');
        if (!$cid) throw new RuntimeException('Akun belum terhubung ke kelas.');
        if ($action === 'post') {
            $body = trim((string)$_POST['body']); $parent = (int)($_POST['parent_id'] ?? 0);
            if ($body === '') throw new RuntimeException('Tulis pesan terlebih dahulu.');
            if ($parent) { $q = $pdo->prepare('SELECT id, user_id, title FROM forum_posts WHERE id=? AND class_id=? AND parent_id IS NULL'); $q->execute([$parent, $cid]); $p = $q->fetch(); if (!$p) throw new RuntimeException('Topik tidak ditemukan.'); }
            $title = $parent ? null : trim((string)($_POST['title'] ?? ''));
            if (!$parent && $title === '') throw new RuntimeException('Judul topik wajib diisi.');
            $pdo->prepare('INSERT INTO forum_posts (class_id, parent_id, user_id, title, body) VALUES (?,?,?,?,?)')->execute([$cid, $parent ?: null, $me, $title ? mb_substr($title, 0, 200) : null, mb_substr($body, 0, 5000)]);
            if ($parent && (int)$p['user_id'] !== $me) ap_notify($pdo, (int)$p['user_id'], 'Balasan baru di forum: ' . $p['title'], mb_strimwidth($body, 0, 120, '…'), 'forum.php?class_id=' . $cid . '#t' . $parent);
            ap_go('forum.php?class_id=' . $cid . ($parent ? '#t' . $parent : ''), $parent ? 'Balasan terkirim.' : 'Topik dibuat.');
        }
        if ($action === 'delete') {
            $q = $pdo->prepare('SELECT user_id FROM forum_posts WHERE id=? AND class_id=?'); $q->execute([(int)$_POST['id'], $cid]); $owner = $q->fetchColumn();
            if ($owner === false || (!$isStaff && (int)$owner !== $me)) throw new RuntimeException('Tidak dapat menghapus pesan ini.');
            $pdo->prepare('DELETE FROM forum_posts WHERE id=? OR parent_id=?')->execute([(int)$_POST['id'], (int)$_POST['id']]);
            ap_go('forum.php?class_id=' . $cid, 'Pesan dihapus.');
        }
    } catch (Throwable $ex) { $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Gagal: ' . $ex->getMessage(); }
}

$threads = []; $replies = [];
if ($cid) {
    $q = $pdo->prepare('SELECT f.*, u.name, u.role FROM forum_posts f LEFT JOIN users u ON u.id=f.user_id WHERE f.class_id=? AND f.parent_id IS NULL ORDER BY f.id DESC LIMIT 50'); $q->execute([$cid]); $threads = $q->fetchAll();
    if ($threads) { $in = implode(',', array_map(fn($t) => (int)$t['id'], $threads)); foreach ($pdo->query("SELECT f.*, u.name, u.role FROM forum_posts f LEFT JOIN users u ON u.id=f.user_id WHERE f.parent_id IN ($in) ORDER BY f.id")->fetchAll() as $r) $replies[(int)$r['parent_id']][] = $r; }
}
$roleBadge = fn($r) => in_array($r, ['guru','super_admin','admin_tu'], true) ? ' <span class="ap-pill info">' . e(ap_term('guru')) . '</span>' : '';

ap_page_start('Forum Kelas', 'DISKUSI', 'Tanya jawab per ' . strtolower(ap_term('kelas')) . '. Jaga adab dan bahasa yang santun.');
echo ap_alerts($success, $error);
if ($isStaff): ?><form class="ap-filter" method="get"><label><?=e(ap_term('kelas'))?><select name="class_id" onchange="this.form.submit()"><?=ap_options($classes, $cid, 'id', 'label')?></select></label></form><?php endif; ?>
<?php if (!$cid): ?><section class="panel"><div class="empty-state"><strong>Belum ada kelas</strong></div></section><?php else: ?>
<section class="panel form-panel"><form method="post" class="data-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="post"><input type="hidden" name="class_id" value="<?=$cid?>"><label class="span-2">Judul topik<input name="title" required maxlength="200" placeholder="Pertanyaan tentang PR Matematika bab 3"></label><label class="span-2">Isi<textarea name="body" rows="3" required></textarea></label><div class="form-actions"><button class="btn primary">Buat topik</button></div></form></section>
<?php if (!$threads): ?><section class="panel"><div class="empty-state"><strong>Belum ada diskusi</strong></div></section><?php endif; ?>
<?php foreach ($threads as $t): ?><div class="ap-forum-post" id="t<?=(int)$t['id']?>"><div class="meta"><strong><?=e($t['name'])?></strong><?=$roleBadge($t['role'])?> · <?=e(date('d/m/Y H:i', strtotime($t['created_at'])))?></div><h3 style="margin:0 0 6px"><?=e($t['title'])?></h3><div><?=nl2br(e($t['body']))?></div>
<?php foreach ($replies[(int)$t['id']] ?? [] as $r): ?><div class="ap-forum-reply"><div class="meta"><strong><?=e($r['name'])?></strong><?=$roleBadge($r['role'])?> · <?=e(date('d/m H:i', strtotime($r['created_at'])))?><?php if ($isStaff || (int)$r['user_id'] === $me): ?> <form method="post" class="inline-form"><?=ap_csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn tiny">hapus</button></form><?php endif; ?></div><?=nl2br(e($r['body']))?></div><?php endforeach; ?>
<form method="post" class="ap-filter" style="margin-top:8px"><?=ap_csrf_field()?><input type="hidden" name="action" value="post"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="parent_id" value="<?=(int)$t['id']?>"><input name="body" placeholder="Tulis balasan..." required style="flex:1;min-width:200px"><button class="btn tiny primary">Balas</button>
<?php if ($isStaff || (int)$t['user_id'] === $me): ?></form><form method="post" class="inline-form" onsubmit="return confirm('Hapus topik beserta balasannya?')"><?=ap_csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="class_id" value="<?=$cid?>"><input type="hidden" name="id" value="<?=(int)$t['id']?>"><button class="btn tiny danger-btn">Hapus topik</button><?php endif; ?></form></div>
<?php endforeach; endif;
ap_page_end();
