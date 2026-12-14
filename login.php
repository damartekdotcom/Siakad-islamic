<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) redirect((current_user()['role'] ?? '') === 'siswa' ? 'student-portal.php' : 'dashboard.php');
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $login = trim($_POST['login'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $stmt = $pdo->prepare('SELECT id,name,username,email,password,role,is_active FROM users WHERE username = ? OR email = ? LIMIT 1');
    $stmt->execute([$login, $login]);
    $user = $stmt->fetch();
    if ($user && (int)$user['is_active'] === 1 && password_verify($password, $user['password'])) {
        session_regenerate_id(true);
        unset($user['password'], $user['is_active']);
        $_SESSION['user'] = $user;
        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$user['id']]);
        audit_log($pdo, 'login_success', 'Login berhasil');
        redirect(($user['role'] ?? '') === 'siswa' ? 'student-portal.php' : 'dashboard.php');
    }
    audit_log($pdo, 'login_failed', 'Login gagal untuk identitas: ' . substr($login, 0, 80));
    $error = 'Username/email atau password salah, atau akun tidak aktif.';
}
$appName = $config['app_name'] ?? 'Sekolah Damartek';
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="theme-color" content="#2563eb"><title>Login - <?=e(PWA_APP_NAME)?> · <?=e($appName)?></title><?=app_icon_tags()?><link rel="stylesheet" href="<?=e(asset_url('assets/css/app.css'))?>"></head>
<body class="login-page"><main class="login-wrap"><section class="login-brand"><div class="brand-mark large app-logo"><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt="Logo <?=e(PWA_APP_NAME)?>"></div><p class="eyebrow">SCHOOL MANAGEMENT SYSTEM</p><h1>Semua kebutuhan sekolah, dalam satu platform.</h1><p>Akademik, pembelajaran, presensi, dan administrasi sekolah terintegrasi.</p><div class="brand-footer">PT Damartek Technology Solutions</div></section><section class="login-panel"><div class="login-panel-inner"><div class="mobile-brand"><div class="brand-mark app-logo"><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt="Logo <?=e(PWA_APP_NAME)?>"></div><span><?=e(PWA_APP_NAME)?> · <?=e($appName)?></span></div><p class="eyebrow">SELAMAT DATANG</p><h2>Masuk ke akun Anda</h2><p class="muted">Gunakan username atau email dan password.</p><?php if ($error): ?><div class="alert danger"><?=e($error)?></div><?php endif; ?><?php if ($notice): ?><div class="alert success"><?=e($notice)?></div><?php endif; ?><form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><label>Username atau email<input name="login" autocomplete="username" placeholder="Masukkan username/email" required autofocus></label><label>Password<input type="password" name="password" autocomplete="current-password" placeholder="Masukkan password" required></label><button class="btn primary full" type="submit">Masuk <span aria-hidden="true">→</span></button></form><p class="register-cta">Belum punya akun? <a href="register.php">Daftar akun siswa</a></p><button type="button" class="pwa-install" data-pwa-install><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt=""> Pasang aplikasi <?=e(PWA_APP_NAME)?> di HP</button></div></section></main><script src="<?=e(asset_url('assets/js/app.js'))?>"></script><script src="<?=e(asset_url('assets/js/pwa.js'))?>"></script></body></html>
