<?php
require_once __DIR__ . '/includes/bootstrap.php';
if (is_logged_in()) {
    if ((current_user()['role'] ?? '') === 'siswa') redirect('student-portal.php');
    redirect('dashboard.php');
}
redirect('login.php');
