<?php
declare(strict_types=1);

// A07 penjadwalan otomatis dan A08 deteksi bentrok jadwal (guru, ruang, kelas).

const AP_DAYS = ['Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];

/** Daftar bentrok untuk satu jadwal. Kosong = aman. */
function ap_schedule_conflicts(PDO $pdo, string $day, string $start, string $end, ?int $classId, string $teacher, string $room, int $excludeId = 0): array {
    $st = $pdo->prepare('SELECT s.id, s.class_id, s.teacher_name, s.room, s.start_time, s.end_time, c.name AS class_name, sub.name AS subject_name FROM schedules s LEFT JOIN classes c ON c.id=s.class_id LEFT JOIN subjects sub ON sub.id=s.subject_id WHERE s.day_name=? AND s.id<>? AND s.start_time<? AND s.end_time>?');
    $st->execute([$day, $excludeId, $end, $start]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $when = substr((string)$r['start_time'], 0, 5) . '-' . substr((string)$r['end_time'], 0, 5);
        $what = ($r['subject_name'] ?: 'mapel') . ' kelas ' . ($r['class_name'] ?: '-') . ' (' . $day . ' ' . $when . ')';
        if ($classId && (int)$r['class_id'] === $classId) $out[] = 'Kelas sudah ada jadwal: ' . $what;
        if ($teacher !== '' && strcasecmp(trim((string)$r['teacher_name']), trim($teacher)) === 0) $out[] = 'Guru ' . $teacher . ' sudah mengajar: ' . $what;
        if ($room !== '' && strcasecmp(trim((string)$r['room']), trim($room)) === 0) $out[] = 'Ruang ' . $room . ' sudah dipakai: ' . $what;
    }
    return array_values(array_unique($out));
}

/** Semua bentrok pada jadwal yang tersimpan (untuk laporan). */
function ap_all_schedule_conflicts(PDO $pdo): array {
    $rows = $pdo->query('SELECT id, day_name, start_time, end_time, class_id, teacher_name, room FROM schedules ORDER BY id')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        foreach (ap_schedule_conflicts($pdo, $r['day_name'], (string)$r['start_time'], (string)$r['end_time'], $r['class_id'] ? (int)$r['class_id'] : null, (string)$r['teacher_name'], (string)$r['room'], (int)$r['id']) as $m) $out[$m] = true;
    }
    return array_keys($out);
}

/** Jam pelajaran ke-n: [mulai, selesai] dalam format H:i. */
function ap_slot_times(array $cfg): array {
    $slots = []; $t = strtotime('2000-01-01 ' . $cfg['start']);
    for ($i = 1; $i <= $cfg['per_day']; $i++) {
        $s = $t; $t += $cfg['minutes'] * 60; $slots[$i] = [date('H:i', $s), date('H:i', $t)];
        if (in_array($i, $cfg['breaks'], true)) $t += $cfg['break_minutes'] * 60;
    }
    return $slots;
}

/**
 * Susun jadwal dari kurikulum (kelas × mapel × jam/minggu × guru). Guru tidak boleh di dua kelas pada jam yang sama,
 * mapel dipecah per blok maks. 2 JP dan disebar ke hari berbeda. Mengembalikan [baris jadwal, catatan jam yang tidak muat].
 */
function ap_generate_schedule(PDO $pdo, array $classIds, array $cfg): array {
    $days = $cfg['days']; $slots = ap_slot_times($cfg); $n = count($slots);
    // Jadwal kelas lain yang tidak ikut disusun ulang tetap mengikat guru.
    $busyTeacher = [];
    $in = $classIds ? implode(',', array_map('intval', $classIds)) : '0';
    foreach ($pdo->query("SELECT day_name, start_time, end_time, teacher_name FROM schedules WHERE class_id IS NULL OR class_id NOT IN ($in)")->fetchAll() as $r) {
        foreach ($slots as $i => [$s, $e]) if ($s < substr((string)$r['end_time'], 0, 5) && $e > substr((string)$r['start_time'], 0, 5)) $busyTeacher[mb_strtolower(trim((string)$r['teacher_name']))][$r['day_name']][$i] = true;
    }
    $busyClass = []; $rows = []; $notes = [];
    $st = $pdo->prepare("SELECT cu.class_id, cu.subject_id, cu.hours_per_week, t.full_name AS teacher_name, sub.name AS subject_name, c.name AS class_name FROM curriculum cu JOIN subjects sub ON sub.id=cu.subject_id JOIN classes c ON c.id=cu.class_id LEFT JOIN teachers t ON t.id=cu.teacher_id WHERE cu.class_id IN ($in) ORDER BY cu.hours_per_week DESC, cu.id");
    $st->execute();
    $items = $st->fetchAll();
    foreach ($items as $it) {
        $left = (int)$it['hours_per_week']; $teacher = (string)($it['teacher_name'] ?? ''); $tk = mb_strtolower(trim($teacher)); $cid = (int)$it['class_id'];
        $usedDays = [];
        $order = $days; usort($order, fn($a, $b) => count($busyClass[$cid][$a] ?? []) <=> count($busyClass[$cid][$b] ?? []));
        foreach ([2, 1] as $block) {
            foreach ($order as $day) {
                while ($left > 0 && !in_array($day, $usedDays, true)) {
                    $len = min($block, $left); $placed = false;
                    for ($i = 1; $i + $len - 1 <= $n; $i++) {
                        $ok = true;
                        for ($k = $i; $k < $i + $len; $k++) {
                            if (!empty($busyClass[$cid][$day][$k]) || ($tk !== '' && !empty($busyTeacher[$tk][$day][$k]))) { $ok = false; break; }
                            if ($k > $i && in_array($k - 1, $cfg['breaks'], true)) { $ok = false; break; } // blok tidak melewati istirahat
                        }
                        if (!$ok) continue;
                        for ($k = $i; $k < $i + $len; $k++) { $busyClass[$cid][$day][$k] = true; if ($tk !== '') $busyTeacher[$tk][$day][$k] = true; }
                        $rows[] = ['class_id' => $cid, 'subject_id' => (int)$it['subject_id'], 'teacher_name' => $teacher, 'day_name' => $day, 'start_time' => $slots[$i][0], 'end_time' => $slots[$i + $len - 1][1]];
                        $left -= $len; $usedDays[] = $day; $placed = true; break;
                    }
                    if (!$placed) break;
                }
                if ($left <= 0) break;
            }
            if ($left <= 0) break;
            $usedDays = []; // blok berikutnya boleh di hari yang sama bila hari lain penuh
        }
        if ($left > 0) $notes[] = $it['class_name'] . ' — ' . $it['subject_name'] . ': ' . $left . ' JP tidak muat (guru/kelas penuh).';
    }
    return [$rows, $notes];
}
