<?php
// Halaman publik verifikasi keaslian surat (tujuan QR pada surat & lembar disposisi). Tidak perlu login.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/letters.php';
letters_ensure_schema($pdo);
header('X-Robots-Tag: noindex');
$t = strtolower((string)($_GET['t'] ?? ''));
$l = []; $color = kop_color($pdo); $school = letter_school($pdo);
if (valid_token($t)) {
    $q = $pdo->prepare('SELECT l.direction,l.number,l.letter_date,l.subject,l.party,s.name signer_name,s.title signer_title,s.nip signer_nip,s.signature_path FROM letters l LEFT JOIN letter_signatories s ON s.id=l.signatory_id WHERE l.verify_token=?');
    $q->execute([$t]); $l = $q->fetch() ?: [];
} ?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><?=app_icon_tags(false)?><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Verifikasi Surat - <?= e($school['school_name'] ?? 'Sekolah') ?></title>
<style>*{box-sizing:border-box}body{font:15px Arial,sans-serif;background:#f1f5f3;margin:0;padding:16px;color:#111}.c{max-width:560px;margin:20px auto;background:#fff;border-radius:16px;padding:22px 24px;box-shadow:0 10px 30px rgba(0,0,0,.08);border-top:6px solid <?= e($color) ?>}
<?= kop_css($color) ?>.kop{border-top:0}.kop h1{font-size:14pt}.kop img.logo{height:48px}.kop-line{margin-bottom:14px}
.ok{color:#15803d}.no{color:#b91c1c}dt{color:#6b7280;font-size:13px;margin-top:10px}dd{margin:0;font-weight:bold}
.signer{margin-top:16px;padding:12px;border:1px solid #e5e7eb;border-radius:12px}.signer img.sig{max-height:54px;max-width:160px;display:block;mix-blend-mode:multiply;margin-top:4px}
@media(max-width:520px){.kop .sp{display:none}}</style></head><body><div class="c">
<?= kop_html($pdo) ?>
<?php if ($l): ?><h2 class="ok">✔ <?= $l['direction'] === 'in' ? 'Disposisi surat masuk' : 'Surat' ?> terdaftar resmi</h2><p>Dokumen ini tercatat dalam arsip surat <?= e($school['school_name'] ?? '') ?>.</p>
<dl><dt>Nomor</dt><dd><?= e($l['number']) ?></dd><dt>Tanggal</dt><dd><?= e(id_date((string)$l['letter_date'])) ?></dd><dt>Perihal</dt><dd><?= e($l['subject']) ?></dd>
<dt><?= $l['direction'] === 'in' ? 'Pengirim' : 'Ditujukan kepada' ?></dt><dd><?= e($l['party'] ?: '-') ?></dd></dl>
<?php if ($l['signer_name']): ?><div class="signer"><div style="font-size:12px;color:#6b7280">DITANDATANGANI OLEH</div><b><?= e($l['signer_name']) ?></b><div><?= e($l['signer_title']) ?><?= $l['signer_nip'] ? ' · NIP ' . e($l['signer_nip']) : '' ?></div>
<?php if ($l['signature_path']): ?><img class="sig" src="<?= e($l['signature_path']) ?>" alt="Tanda tangan"><?php endif; ?></div><?php endif; ?>
<p style="font-size:12px;color:#6b7280;margin-top:16px">Cocokkan nomor, tanggal, dan perihal di atas dengan surat yang Anda terima. Bila berbeda, surat tersebut bukan dokumen resmi.</p>
<?php else: ?><h2 class="no">✖ Surat tidak ditemukan</h2><p>Kode verifikasi tidak terdaftar. Surat mungkin tidak asli atau sudah dihapus dari arsip.</p><?php endif; ?>
</div></body></html>
