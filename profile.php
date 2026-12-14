<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
require_feature_access('profile');

// Admin dapat mengatur foto akun lain lewat ?user=ID; pengguna lain hanya akunnya sendiri.
$isAdmin = has_role(['super_admin','admin_tu']);
$me = (int)current_user()['id'];
$targetId = $isAdmin ? (int)($_GET['user'] ?? $_POST['user_id'] ?? $me) : $me;
$st = $pdo->prepare('SELECT id,name,username,email,role,photo_path,created_at,last_login_at FROM users WHERE id=?');
$st->execute([$targetId]); $target = $st->fetch();
if (!$target) { http_response_code(404); exit('Pengguna tidak ditemukan.'); }
$error = ''; $success = (string)($_SESSION['profile_flash'] ?? ''); unset($_SESSION['profile_flash']);

function avatar_delete_file(?string $path): void {
    $path = (string)$path;
    if ($path !== '' && str_starts_with($path, 'assets/uploads/avatars/') && !str_contains($path, '..')) { $f = __DIR__ . '/' . $path; if (is_file($f)) @unlink($f); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'upload_photo') {
            $up = $_FILES['photo'] ?? null;
            if (!$up || $up['error'] === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Pilih foto terlebih dahulu.');
            if ($up['error'] !== UPLOAD_ERR_OK || $up['size'] > 2 * 1024 * 1024) throw new RuntimeException('Foto gagal diunggah atau lebih dari 2 MB.');
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if (!$ext || !@getimagesize($up['tmp_name'])) throw new RuntimeException('Foto harus berupa gambar JPG, PNG, atau WEBP.');
            $dir = __DIR__ . '/assets/uploads/avatars';
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException('Folder foto profil gagal dibuat.');
            $fn = 'avatar_' . $target['id'] . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (!move_uploaded_file($up['tmp_name'], $dir . '/' . $fn)) throw new RuntimeException('Foto gagal disimpan.');
            $pdo->prepare('UPDATE users SET photo_path=? WHERE id=?')->execute(['assets/uploads/avatars/' . $fn, $target['id']]);
            avatar_delete_file($target['photo_path']);
            audit_log($pdo, 'profile_photo_updated', $target['username']);
            $_SESSION['profile_flash'] = 'Foto profil berhasil diperbarui.';
        } elseif ($action === 'remove_photo') {
            $pdo->prepare('UPDATE users SET photo_path=NULL WHERE id=?')->execute([$target['id']]);
            avatar_delete_file($target['photo_path']);
            audit_log($pdo, 'profile_photo_removed', $target['username']);
            $_SESSION['profile_flash'] = 'Foto profil dihapus.';
        } elseif ($action === 'change_password' && (int)$target['id'] === $me) {
            // E14: ganti kata sandi akun sendiri.
            $cur = (string)($_POST['current_password'] ?? ''); $new = (string)($_POST['new_password'] ?? ''); $re = (string)($_POST['repeat_password'] ?? '');
            $q = $pdo->prepare('SELECT password FROM users WHERE id=?'); $q->execute([$me]);
            if (!password_verify($cur, (string)$q->fetchColumn())) throw new RuntimeException('Kata sandi lama salah.');
            if (strlen($new) < 8 || $new !== $re) throw new RuntimeException('Kata sandi baru minimal 8 karakter dan ulangannya harus sama.');
            $pdo->prepare('UPDATE users SET password=? WHERE id=?')->execute([password_hash($new, PASSWORD_DEFAULT), $me]);
            session_regenerate_id(true);
            audit_log($pdo, 'password_changed', $target['username']);
            $_SESSION['profile_flash'] = 'Kata sandi berhasil diganti.';
        } else throw new RuntimeException('Aksi tidak dikenal.');
        redirect('profile.php' . ($target['id'] !== $me ? '?user=' . (int)$target['id'] : ''));
    } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'Permintaan gagal diproses.'; }
}

$roleLabels = ['super_admin'=>'Super Admin','admin_tu'=>'Admin / Tata Usaha','guru'=>'Guru','guru_bk'=>'Guru BK','bendahara'=>'Bendahara','operator'=>'Operator','staff'=>'Staff','siswa'=>'Siswa','orang_tua'=>'Orang Tua','calon_siswa'=>'Calon Siswa','vendor_kantin'=>'Vendor Kantin','kasir_kantin'=>'Kasir Kantin'];
$student = $target['role'] === 'siswa' ? student_for_user($pdo, $target) : null;
$others = [];
if ($isAdmin) {
    $q = trim((string)($_GET['q'] ?? ''));
    $sql = 'SELECT id,name,username,role,photo_path FROM users'; $args = [];
    if ($q !== '') { $sql .= ' WHERE name LIKE ? OR username LIKE ?'; $args = ["%$q%", "%$q%"]; }
    $st = $pdo->prepare($sql . ' ORDER BY (photo_path IS NULL) DESC, name LIMIT 300'); $st->execute($args); $others = $st->fetchAll();
}
$pageTitle = 'Profil Saya';
require __DIR__ . '/views/header.php';
?>
<style>
.profile-card{display:flex;gap:22px;align-items:center;flex-wrap:wrap}
.profile-photo{width:128px;height:128px;border-radius:50%;overflow:hidden;display:grid;place-items:center;background:#dbeafe;color:#1d4ed8;font-size:46px;font-weight:800;flex-shrink:0;border:4px solid #fff;box-shadow:0 8px 24px #1f304e1f}
.profile-photo img{width:100%;height:100%;object-fit:cover}
.profile-meta p{margin:4px 0;color:var(--muted)}.profile-meta h2{margin:0 0 6px}
.photo-preview{display:none;width:96px;height:96px;border-radius:50%;object-fit:cover;border:3px solid #dbeafe}
.user-photo-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px}
.user-photo-grid a{display:flex;flex-direction:column;align-items:center;gap:6px;padding:14px 8px;border:1px solid var(--line);border-radius:14px;background:#fff;text-align:center}
.user-photo-grid a.current{border-color:var(--primary);box-shadow:0 0 0 3px #2563eb1f}
.user-photo-grid small{color:var(--muted)}
</style>
<section class="welcome-row"><div><p class="eyebrow">AKUN</p><h1><?= $target['id'] === $me ? 'Profil Saya' : 'Foto Profil Pengguna' ?></h1><p class="muted">Foto profil tampil di menu, portal siswa, dan daftar pengguna.</p></div></section>
<?php if ($success): ?><div class="alert success"><?= e($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>
<section class="panel"><div class="profile-card">
<div class="profile-photo"><?php if ($target['photo_path']): ?><img src="<?= e($target['photo_path']) ?>" alt="Foto <?= e($target['name']) ?>"><?php else: ?><?= e(strtoupper(mb_substr($target['name'], 0, 1))) ?><?php endif; ?></div>
<div class="profile-meta"><h2><?= e($target['name']) ?></h2>
<p><i class="fa-solid fa-at"></i> <?= e($target['username']) ?><?= $target['email'] ? ' · ' . e($target['email']) : '' ?></p>
<p><i class="fa-solid fa-user-tag"></i> <?= e($roleLabels[$target['role']] ?? $target['role']) ?></p>
<?php if ($student): ?><p><i class="fa-solid fa-id-card"></i> NISN <?= e($student['nisn'] ?: '-') ?> · <?= e($student['class_name'] ?: 'Kelas belum diatur') ?></p><?php endif; ?>
<?php if ($target['last_login_at']): ?><p><i class="fa-regular fa-clock"></i> Login terakhir <?= e(date('d M Y H:i', strtotime($target['last_login_at']))) ?></p><?php endif; ?></div>
</div></section>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Ganti foto profil</h2><p class="muted">JPG, PNG, atau WEBP · maksimal 2 MB. Gunakan foto wajah yang jelas dan sopan.</p></div></div>
<form method="post" enctype="multipart/form-data" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload_photo"><input type="hidden" name="user_id" value="<?= (int)$target['id'] ?>">
<label>Pilih foto atau ambil dari kamera<input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png,image/webp" required></label>
<div><img id="photoPreview" class="photo-preview" alt="Pratinjau foto"></div>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-upload"></i> Simpan foto</button></div></form>
<?php if ($target['photo_path']): ?><form method="post" onsubmit="return confirm('Hapus foto profil?')" style="margin-top:10px"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_photo"><input type="hidden" name="user_id" value="<?= (int)$target['id'] ?>"><button class="btn tiny danger-btn">Hapus foto</button></form><?php endif; ?>
</section>
<?php if ((int)$target['id'] === $me): ?>
<section class="panel form-panel"><div class="panel-heading"><div><h2>Ganti kata sandi</h2><p class="muted">Minimal 8 karakter. Jangan berikan kata sandi kepada siapa pun.</p></div></div>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_password">
<label>Kata sandi lama<input type="password" name="current_password" required autocomplete="current-password"></label>
<label>Kata sandi baru<input type="password" name="new_password" required minlength="8" autocomplete="new-password"></label>
<label>Ulangi kata sandi baru<input type="password" name="repeat_password" required minlength="8" autocomplete="new-password"></label>
<div class="form-actions"><button class="btn primary"><i class="fa-solid fa-key"></i> Simpan kata sandi</button></div></form></section>
<?php endif; ?>
<?php if ($isAdmin): ?>
<section class="panel"><div class="panel-heading"><div><h2>Foto profil semua pengguna</h2><p class="muted">Pengguna yang belum punya foto ditampilkan lebih dulu. Klik untuk mengatur fotonya.</p></div>
<form class="table-search" method="get"><input name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="Cari nama/username..."></form></div>
<div class="user-photo-grid"><?php foreach ($others as $u): ?><a href="profile.php?user=<?= (int)$u['id'] ?>" class="<?= (int)$u['id'] === (int)$target['id'] ? 'current' : '' ?>"><?= avatar_html((int)$u['id'], $u['name'], 'avatar avatar-lg', $u['photo_path']) ?><strong><?= e($u['name']) ?></strong><small><?= e($roleLabels[$u['role']] ?? $u['role']) ?><?= $u['photo_path'] ? '' : ' · belum ada foto' ?></small></a><?php endforeach; ?></div>
</section>
<?php endif; ?>
<script>document.getElementById('photoInput').addEventListener('change',function(){var p=document.getElementById('photoPreview');if(this.files[0]){p.src=URL.createObjectURL(this.files[0]);p.style.display='block';}});</script>
<?php require __DIR__ . '/views/footer.php'; ?>
