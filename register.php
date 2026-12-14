<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) redirect((current_user()['role'] ?? '') === 'siswa' ? 'student-portal.php' : 'dashboard.php');
$error=''; $success='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    $name=trim($_POST['name']??'');
    $username=trim($_POST['username']??'');
    $email=trim($_POST['email']??'');
    $password=(string)($_POST['password']??'');
    $repassword=(string)($_POST['repassword']??'');
    if ($name==='' || $username==='' || $password==='') $error='Nama, username, dan password wajib diisi.';
    elseif (!preg_match('/^[a-zA-Z0-9._-]{4,40}$/',$username)) $error='Username harus 4–40 karakter dan hanya boleh berisi huruf, angka, titik, garis bawah, atau tanda hubung.';
    elseif ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) $error='Format email tidak valid.';
    elseif (strlen($password)<8) $error='Password minimal 8 karakter.';
    elseif ($password!==$repassword) $error='Password dan repassword tidak sama.';
    else {
        try {
            $stmt=$pdo->prepare("INSERT INTO users (name,username,email,password,role,is_active,approval_status,created_at) VALUES (?,?,?,?, 'siswa',0,'pending',NOW())");
            $stmt->execute([$name,$username,$email!==''?$email:null,password_hash($password,PASSWORD_DEFAULT)]);
            audit_log($pdo,'registration_pending','Pendaftaran akun siswa: '.$username);
            notify_admin($pdo, 'Pendaftaran akun siswa baru', 'Nama: '.$name.' | Username: '.$username.' | Email: '.($email!==''?$email:'-'), 'registration');
            $success='Pendaftaran berhasil dikirim. Akun menunggu persetujuan admin sebelum dapat digunakan.';
        } catch(Throwable $e) { $error='Username atau email sudah digunakan. Silakan gunakan yang lain.'; }
    }
}
$appName=$config['app_name']??'Portal Siswa';
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1"><meta name="theme-color" content="#2563eb"><title>Daftar Akun - <?=e(PWA_APP_NAME)?> · <?=e($appName)?></title><?=app_icon_tags()?><link rel="stylesheet" href="<?=e(asset_url('assets/css/app.css'))?>"><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css"></head><body class="mobile-auth-page"><main class="mobile-auth-card"><a class="auth-back" href="login.php"><i class="fa-solid fa-arrow-left"></i> Kembali ke login</a><div class="auth-logo"><span class="brand-mark app-logo"><img src="<?=e(asset_url('assets/icons/icon-192.png'))?>" alt="Logo <?=e(PWA_APP_NAME)?>"></span></div><p class="eyebrow">PORTAL SISWA</p><h1>Buat akun siswa</h1><p class="auth-subtitle">Isi data akun. Admin sekolah akan memeriksa dan menyetujui pendaftaran.</p>
<?php if($error):?><div class="alert danger"><?=e($error)?></div><?php endif;?>
<?php if($success):?><div class="alert success"><?=e($success)?><p><a href="login.php">Kembali ke login</a></p></div><?php endif;?>
<form method="post" class="auth-form"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><label>Nama lengkap<input name="name" value="<?=e($_POST['name']??'')?>" placeholder="Nama sesuai data sekolah" required></label><label>Username<input name="username" value="<?=e($_POST['username']??'')?>" minlength="4" maxlength="40" autocomplete="username" placeholder="Buat username" required></label><label>Email (opsional)<input type="email" name="email" value="<?=e($_POST['email']??'')?>" autocomplete="email" placeholder="nama@email.com"></label><label>Password<input type="password" name="password" minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter" required></label><label>Repassword<input type="password" name="repassword" minlength="8" autocomplete="new-password" placeholder="Ulangi password" required></label><button class="btn primary full" type="submit">Kirim pendaftaran <i class="fa-solid fa-arrow-right"></i></button></form><p class="auth-footnote"><i class="fa-solid fa-shield-halved"></i> Akun baru belum dapat login sampai disetujui admin.</p></main><script src="<?=e(asset_url('assets/js/app.js'))?>"></script><script src="<?=e(asset_url('assets/js/pwa.js'))?>"></script></body></html>
