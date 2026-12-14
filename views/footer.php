<?php if (strtolower(trim((string)(current_user()['role'] ?? ''))) === 'siswa'): ?>
</main>
<nav class="student-bottom-nav" aria-label="Navigasi siswa">
<a class="<?=basename($_SERVER['PHP_SELF'])==='student-portal.php'?'selected':''?>" href="student-portal.php"><i class="fa-solid fa-house"></i><span>Beranda</span></a>
<a class="<?=basename($_SERVER['PHP_SELF'])==='module.php' && in_array(($_GET['m']??''),['schedules'],true)?'selected':''?>" href="module.php?m=schedules"><i class="fa-regular fa-calendar"></i><span>Jadwal</span></a>
<a class="attendance-nav <?=basename($_SERVER['PHP_SELF'])==='module.php' && (($_GET['m']??'')==='attendance')?'selected':''?>" href="module.php?m=attendance"><i class="fa-solid fa-camera-retro"></i><span>Presensi</span></a>
<a class="<?=in_array(basename($_SERVER['PHP_SELF']),['quiz.php'],true)?'selected':''?>" href="quiz.php"><i class="fa-solid fa-list-check"></i><span>Soal</span></a>
<a class="<?=basename($_SERVER['PHP_SELF'])==='module.php' && in_array(($_GET['m']??''),['materials','assignments','exams','grades'],true)?'selected':''?>" href="module.php?m=materials"><i class="fa-solid fa-book-open"></i><span>Belajar</span></a>
</nav>
<div class="student-toast" id="studentToast" role="status" aria-live="polite"><span class="student-toast-icon"><i class="fa-solid fa-circle-check"></i></span><span class="student-toast-message"></span><button type="button" aria-label="Tutup notifikasi" onclick="this.parentElement.classList.remove('show')">×</button></div>
<script src="<?=e(asset_url('assets/js/app.js'))?>"></script><script src="<?=e(asset_url('assets/js/pwa.js'))?>"></script></body></html>
<?php else: ?>
</div><footer class="app-footer"><span>© <?=date('Y')?> <?=e(($schoolProfile['school_name'] ?? '') ?: ($config['app_name'] ?? 'Sekolah Damartek'))?></span><span>PT Damartek Technology Solutions</span></footer></main></div><script src="<?=e(asset_url('assets/js/app.js'))?>"></script></body></html>
<?php endif; ?>
