<?php
require_once __DIR__.'/includes/bootstrap.php';
require_login();
require_feature_access('quiz');

$pdo->exec("CREATE TABLE IF NOT EXISTS quiz_sets (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 title VARCHAR(200) NOT NULL,
 subject_name VARCHAR(120) NULL,
 class_name VARCHAR(100) NOT NULL,
 lesson_order INT NOT NULL DEFAULT 1,
 description TEXT NULL,
 created_by INT UNSIGNED NULL,
 material_id INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(class_name,subject_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$quizCols=$pdo->query('SHOW COLUMNS FROM quiz_sets')->fetchAll(PDO::FETCH_COLUMN);
if(!in_array('material_id',$quizCols,true)) $pdo->exec('ALTER TABLE quiz_sets ADD COLUMN material_id INT UNSIGNED NULL AFTER created_by');
$pdo->exec("CREATE TABLE IF NOT EXISTS quiz_questions (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quiz_id INT UNSIGNED NOT NULL,
 question_text TEXT NOT NULL, option_a VARCHAR(500) NOT NULL, option_b VARCHAR(500) NOT NULL,
 option_c VARCHAR(500) NOT NULL, option_d VARCHAR(500) NOT NULL, correct_option CHAR(1) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(quiz_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS subject_quiz_attempts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL,
 class_name VARCHAR(100) NOT NULL, subject_name VARCHAR(120) NOT NULL,
 score DECIMAL(5,2) NOT NULL, correct_count INT NOT NULL, total_questions INT NOT NULL,
 attempt_no INT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(student_id,class_name,subject_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS subject_quiz_progress (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, student_id INT UNSIGNED NOT NULL,
 class_name VARCHAR(100) NOT NULL, subject_name VARCHAR(120) NOT NULL,
 best_score DECIMAL(5,2) NOT NULL DEFAULT 0, passed TINYINT(1) NOT NULL DEFAULT 0,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uniq_student_subject(student_id,class_name,subject_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$user=current_user();
$isAdmin=has_role(['super_admin','superadmin','admin','admin_tu','guru','operator']);
$message=''; $error=''; $student=null; $studentId=0; $className='';
if(has_role(['siswa'])) {
 $st=$pdo->prepare('SELECT s.*,c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.user_id=? LIMIT 1');
 $st->execute([$user['id']]); $student=$st->fetch();
 if(!$student && !empty($user['username'])) { $st=$pdo->prepare('SELECT s.*,c.name AS class_name FROM students s LEFT JOIN classes c ON c.id=s.class_id WHERE s.nisn=? LIMIT 1'); $st->execute([$user['username']]); $student=$st->fetch(); }
 $studentId=(int)($student['id']??0); $className=trim((string)($student['class_name']??''));
}
function quiz_subject_key(string $s): string { return trim($s); }

if($_SERVER['REQUEST_METHOD']==='POST') {
 try {
  verify_csrf();
  $action=(string)($_POST['action']??'');
  if($isAdmin && $action==='create_quiz') {
   $materialId=(int)($_POST['material_id']??0); $order=max(1,(int)($_POST['lesson_order']??1));
   $st=$pdo->prepare('SELECT * FROM materials WHERE id=?'); $st->execute([$materialId]); $material=$st->fetch();
   if(!$material) throw new RuntimeException('Pilih judul dari menu LMS & Materi terlebih dahulu.');
   $title=trim((string)$material['title']); $subject=trim((string)$material['subject_name']); $class=trim((string)$material['class_name']); $desc=trim((string)$material['description']);
   if($class==='') throw new RuntimeException('Materi LMS belum memiliki kelas. Lengkapi kelas pada menu LMS & Materi.');
   if($subject==='') throw new RuntimeException('Materi LMS belum memiliki mata pelajaran. Lengkapi mata pelajaran terlebih dahulu.');
   $st=$pdo->prepare('SELECT id FROM quiz_sets WHERE material_id=? LIMIT 1'); $st->execute([$materialId]);
   if($st->fetchColumn()) throw new RuntimeException('Materi ini sudah ditambahkan ke bank soal. Tambahkan soal pada baris materi yang sudah ada.');
   $st=$pdo->prepare('INSERT INTO quiz_sets(title,subject_name,class_name,lesson_order,description,created_by,material_id) VALUES(?,?,?,?,?,?,?)');
   $st->execute([$title,$subject,$class,$order,$desc?:null,$user['id'],$materialId]);
   $message='Judul materi ditambahkan ke bank soal mata pelajaran. Siswa akan mengerjakan kumpulan soal seluruh judul pada mata pelajaran tersebut.';
  } elseif($isAdmin && $action==='add_question') {
   $qid=(int)($_POST['quiz_id']??0); $q=trim((string)($_POST['question_text']??'')); $opts=[];
   foreach(['a','b','c','d'] as $x) $opts[$x]=trim((string)($_POST['option_'.$x]??''));
   $correct=strtolower((string)($_POST['correct_option']??''));
   $st=$pdo->prepare('SELECT id FROM quiz_sets WHERE id=?'); $st->execute([$qid]);
   if(!$st->fetchColumn()||$q===''||in_array('', $opts,true)||!in_array($correct,['a','b','c','d'],true)) throw new RuntimeException('Pilih judul materi yang valid. Pertanyaan, semua pilihan, dan kunci jawaban wajib diisi.');
   $st=$pdo->prepare('INSERT INTO quiz_questions(quiz_id,question_text,option_a,option_b,option_c,option_d,correct_option) VALUES(?,?,?,?,?,?,?)');
   $st->execute([$qid,$q,$opts['a'],$opts['b'],$opts['c'],$opts['d'],$correct]);
   $message='Soal berhasil ditambahkan ke bank soal mata pelajaran.';
  } elseif($isAdmin && $action==='delete_quiz') {
   $qid=(int)($_POST['quiz_id']??0);
   $pdo->prepare('DELETE FROM quiz_questions WHERE quiz_id=?')->execute([$qid]);
   $pdo->prepare('DELETE FROM quiz_sets WHERE id=?')->execute([$qid]);
   $message='Judul materi dihapus dari bank soal. Riwayat hasil siswa tetap disimpan.';
  } elseif(!$isAdmin && $action==='submit_subject_quiz' && $studentId>0) {
   $subject=trim((string)($_POST['subject_name']??''));
   if($subject===''||$className==='') throw new RuntimeException('Data kelas atau mata pelajaran siswa belum lengkap.');
   $st=$pdo->prepare("SELECT q.id FROM quiz_sets q JOIN quiz_questions x ON x.quiz_id=q.id WHERE q.class_name=? AND q.subject_name=? GROUP BY q.id");
   $st->execute([$className,$subject]); $quizIds=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));
   if(!$quizIds) throw new RuntimeException('Belum ada soal untuk mata pelajaran ini.');
   $marks=implode(',',array_fill(0,count($quizIds),'?'));
   $st=$pdo->prepare("SELECT id,correct_option FROM quiz_questions WHERE quiz_id IN ($marks)"); $st->execute($quizIds); $keys=$st->fetchAll();
   if(!$keys) throw new RuntimeException('Belum ada soal untuk dikerjakan.');
   $answers=$_POST['answer']??[]; $correct=0;
   foreach($keys as $k) if(isset($answers[$k['id']]) && strtolower((string)$answers[$k['id']])===strtolower((string)$k['correct_option'])) $correct++;
   $total=count($keys); $score=round($correct/$total*100,2);
   $st=$pdo->prepare('SELECT COUNT(*) FROM subject_quiz_attempts WHERE student_id=? AND class_name=? AND subject_name=?'); $st->execute([$studentId,$className,$subject]); $attemptNo=(int)$st->fetchColumn()+1;
   $pdo->prepare('INSERT INTO subject_quiz_attempts(student_id,class_name,subject_name,score,correct_count,total_questions,attempt_no) VALUES(?,?,?,?,?,?,?)')->execute([$studentId,$className,$subject,$score,$correct,$total,$attemptNo]);
   $pdo->prepare('INSERT INTO subject_quiz_progress(student_id,class_name,subject_name,best_score,passed) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE best_score=GREATEST(best_score,VALUES(best_score)),passed=GREATEST(passed,VALUES(passed))')->execute([$studentId,$className,$subject,$score,$score>=60?1:0]);
   $message='Nilai '.$subject.': '.number_format($score,0).' dari 100. '.($score>=60?'Lulus! Kamu dapat melanjutkan latihan atau mata pelajaran lain.':'Belum mencapai 60. Status REMIDI; kamu boleh mengulang kumpulan soal mata pelajaran ini. Percobaan ke-'.$attemptNo.'.');
  } else throw new RuntimeException('Aksi tidak diizinkan.');
 } catch(Throwable $e) { $error=$e->getMessage(); }
}

$pageTitle='Bank Soal Mata Pelajaran & Remidi';
require __DIR__.'/views/header.php';
$materials=[];
try { $materials=$pdo->query('SELECT id,title,subject_name,class_name FROM materials ORDER BY class_name,subject_name,title')->fetchAll(); } catch(Throwable $e) {}
?>
<div class="page-heading"><div><h1>Bank Soal & Remidi</h1><p>Guru mengelola banyak judul materi dalam satu mata pelajaran. Siswa mengerjakan kumpulan soal per mata pelajaran, bukan satu kuis untuk setiap judul.</p></div></div>
<?php if($message):?><div class="alert success"><?=e($message)?></div><?php endif;?>
<?php if($error):?><div class="alert danger"><?=e($error)?></div><?php endif;?>

<?php if($isAdmin):?>
<section class="panel form-panel"><h2>Tambahkan judul materi ke bank soal</h2>
<form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create_quiz">
<label class="span-2">Judul dari LMS & Materi<select name="material_id" required><option value="">Pilih judul materi</option><?php foreach($materials as $m):?><option value="<?=$m['id']?>"><?=e($m['class_name'])?> — <?=e($m['subject_name'])?> — <?=e($m['title'])?></option><?php endforeach;?></select></label>
<label>Urutan materi (opsional)<input type="number" name="lesson_order" min="1" value="1"></label><p class="span-2 muted">Setiap judul menjadi bagian dari bank soal mata pelajaran. Siswa tidak perlu mengerjakan kuis terpisah per judul.</p>
<div class="form-actions"><button class="btn primary">Tambahkan ke bank soal</button></div></form></section>

<section class="panel"><h2>Bank soal per judul materi</h2><p>Tambahkan banyak soal pada setiap judul. Semua soal dari kelas dan mata pelajaran yang sama akan digabungkan untuk latihan siswa.</p>
<?php
$quizzes=$pdo->query('SELECT q.*, (SELECT COUNT(*) FROM quiz_questions x WHERE x.quiz_id=q.id) question_count FROM quiz_sets q ORDER BY q.class_name,q.subject_name,q.lesson_order,q.title')->fetchAll();
if($quizzes):?><div class="table-wrap"><table class="data-table"><thead><tr><th>Kelas</th><th>Mata pelajaran</th><th>Judul materi</th><th>Jumlah soal</th><th>Tambah soal</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($quizzes as $q):?><tr><td><?=e($q['class_name'])?></td><td><?=e($q['subject_name'])?></td><td><?=e($q['title'])?></td><td><?=e($q['question_count'])?></td><td><details><summary>Tambah soal</summary><form method="post" class="data-form"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="add_question"><input type="hidden" name="quiz_id" value="<?=$q['id']?>"><label class="span-2">Pertanyaan<textarea name="question_text" required></textarea></label><?php foreach(['a','b','c','d'] as $x):?><label>Pilihan <?=strtoupper($x)?><input name="option_<?=$x?>" required></label><?php endforeach;?><label>Kunci jawaban<select name="correct_option"><option value="a">A</option><option value="b">B</option><option value="c">C</option><option value="d">D</option></select></label><button class="btn primary">Simpan soal</button></form></details></td><td><form method="post" onsubmit="return confirm('Hapus judul dari bank soal? Soal pada judul ini juga akan dihapus.')"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete_quiz"><input type="hidden" name="quiz_id" value="<?=$q['id']?>"><button class="btn tiny danger-btn">Hapus judul</button></form></td></tr><?php endforeach;?>
</tbody></table></div><?php else:?><p>Belum ada judul materi di bank soal. Tambahkan materi di LMS & Materi terlebih dahulu.</p><?php endif;?></section>

<section class="panel"><h2>Monitoring siswa dan remidi</h2>
<?php $reports=$pdo->query("SELECT a.*,s.full_name,s.nisn,(SELECT COUNT(*) FROM subject_quiz_attempts t WHERE t.student_id=a.student_id AND t.class_name COLLATE utf8mb4_unicode_ci=a.class_name COLLATE utf8mb4_unicode_ci AND t.subject_name COLLATE utf8mb4_unicode_ci=a.subject_name COLLATE utf8mb4_unicode_ci) total_attempts,(SELECT SUM(t.score<60) FROM subject_quiz_attempts t WHERE t.student_id=a.student_id AND t.class_name COLLATE utf8mb4_unicode_ci=a.class_name COLLATE utf8mb4_unicode_ci AND t.subject_name COLLATE utf8mb4_unicode_ci=a.subject_name COLLATE utf8mb4_unicode_ci) remedial_count FROM subject_quiz_attempts a JOIN students s ON s.id=a.student_id ORDER BY a.created_at DESC LIMIT 300")->fetchAll();
if($reports):?><div class="table-wrap"><table class="data-table"><thead><tr><th>Tanggal</th><th>Siswa</th><th>Kelas</th><th>Mata pelajaran</th><th>Nilai</th><th>Percobaan</th><th>Remidi (&lt;60)</th><th>Status</th></tr></thead><tbody><?php foreach($reports as $r):?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['full_name'])?><br><small><?=e($r['nisn'])?></small></td><td><?=e($r['class_name'])?></td><td><?=e($r['subject_name'])?></td><td><strong><?=number_format((float)$r['score'],0)?></strong></td><td><?=e($r['total_attempts'])?></td><td><?=e($r['remedial_count']??0)?></td><td><?=((float)$r['score']>=60?'Lanjut':'Remidi')?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p>Belum ada siswa mengerjakan latihan.</p><?php endif;?></section>
<?php else: ?>
<?php if(!$studentId):?><div class="panel">Akun belum terhubung dengan data siswa. Hubungi admin sekolah.</div>
<?php else:
$st=$pdo->prepare("SELECT q.subject_name,COUNT(DISTINCT q.id) title_count,COUNT(x.id) question_count,GROUP_CONCAT(DISTINCT q.title ORDER BY q.title SEPARATOR ' • ') titles,p.best_score,p.passed,(SELECT COUNT(*) FROM subject_quiz_attempts a WHERE a.student_id=? AND a.class_name COLLATE utf8mb4_unicode_ci=q.class_name COLLATE utf8mb4_unicode_ci AND a.subject_name COLLATE utf8mb4_unicode_ci=q.subject_name COLLATE utf8mb4_unicode_ci) attempts,(SELECT SUM(a.score<60) FROM subject_quiz_attempts a WHERE a.student_id=? AND a.class_name COLLATE utf8mb4_unicode_ci=q.class_name COLLATE utf8mb4_unicode_ci AND a.subject_name COLLATE utf8mb4_unicode_ci=q.subject_name COLLATE utf8mb4_unicode_ci) remediations FROM quiz_sets q JOIN quiz_questions x ON x.quiz_id=q.id LEFT JOIN subject_quiz_progress p ON p.student_id=? AND p.class_name COLLATE utf8mb4_unicode_ci=q.class_name COLLATE utf8mb4_unicode_ci AND p.subject_name COLLATE utf8mb4_unicode_ci=q.subject_name COLLATE utf8mb4_unicode_ci WHERE q.class_name=? GROUP BY q.class_name,q.subject_name,p.best_score,p.passed ORDER BY q.subject_name");
$st->execute([$studentId,$studentId,$studentId,$className]);$subjects=$st->fetchAll();
$openSubject=trim((string)($_GET['subject']??'')); $subjectQuiz=null; $questions=[];
if($openSubject!=='') {
 $st=$pdo->prepare("SELECT q.id FROM quiz_sets q JOIN quiz_questions x ON x.quiz_id=q.id WHERE q.class_name=? AND q.subject_name=? GROUP BY q.id");$st->execute([$className,$openSubject]);$ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));
 if($ids){$marks=implode(',',array_fill(0,count($ids),'?'));$st=$pdo->prepare("SELECT x.* FROM quiz_questions x WHERE x.quiz_id IN ($marks) ORDER BY RAND()");$st->execute($ids);$questions=$st->fetchAll();}
}
if($openSubject!=='' && $questions):?>
<section class="panel"><a href="quiz.php" class="btn tiny">← Kembali ke mata pelajaran</a><h2>Latihan: <?=e($openSubject)?></h2><p>Kelas <?=e($className)?> · Semua judul materi dalam mata pelajaran ini digabungkan · Soal diacak · Nilai minimum 60.</p>
<form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="submit_subject_quiz"><input type="hidden" name="subject_name" value="<?=e($openSubject)?>">
<?php foreach($questions as $i=>$q):$opts=['a'=>$q['option_a'],'b'=>$q['option_b'],'c'=>$q['option_c'],'d'=>$q['option_d']];$letters=array_keys($opts);shuffle($letters);?>
<fieldset class="panel"><legend><strong><?=($i+1)?>. <?=e($q['question_text'])?></strong></legend><?php foreach($letters as $letter):?><label style="display:block;padding:8px"><input type="radio" name="answer[<?=$q['id']?>]" value="<?=$letter?>" required> <?=strtoupper($letter)?>. <?=e($opts[$letter])?></label><?php endforeach;?></fieldset>
<?php endforeach;?><button class="btn primary">Kirim semua jawaban</button></form></section>
<?php elseif($openSubject!==''):?><div class="panel">Belum ada soal pada mata pelajaran ini.</div><?php endif;?>
<section class="panel"><h2>Latihan per mata pelajaran — Kelas <?=e($className)?></h2><p>Kamu mengerjakan satu kumpulan soal untuk setiap mata pelajaran, bukan mengerjakan satu per satu judul materi.</p>
<?php if($subjects):?><div class="table-wrap"><table class="data-table"><thead><tr><th>Mata pelajaran</th><th>Judul materi</th><th>Total soal</th><th>Nilai terbaik</th><th>Percobaan</th><th>Remidi</th><th>Status</th><th>Aksi</th></tr></thead><tbody>
<?php foreach($subjects as $sub):?><tr><td><strong><?=e($sub['subject_name'])?></strong></td><td><?=e($sub['title_count'])?> judul<br><small><?=e($sub['titles'])?></small></td><td><?=e($sub['question_count'])?></td><td><?=$sub['best_score']!==null?number_format((float)$sub['best_score'],0):'—'?></td><td><?=e($sub['attempts'])?></td><td><?=e($sub['remediations']??0)?></td><td><?=((int)$sub['passed']?'Lulus':(((int)$sub['attempts']>0)?'Remidi':'Belum dikerjakan'))?></td><td><?php if((int)$sub['question_count']>0):?><a class="btn tiny primary" href="quiz.php?subject=<?=rawurlencode($sub['subject_name'])?>"><?=((int)$sub['attempts']>0 && !(int)$sub['passed'])?'Remidi / Ulangi':'Mulai latihan'?></a><?php else:?>—<?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php else:?><p>Belum ada bank soal untuk kelasmu. Guru akan menambahkan soal sesuai mata pelajaran.</p><?php endif;?></section>
<?php endif;?>
<?php endif;?>
<?php require __DIR__.'/views/footer.php'; ?>
