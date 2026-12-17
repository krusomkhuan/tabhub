<?php
/** API ค่าสอนเกินภาระงาน */

function assert_ot_teacher(array $me, $teacherId): void {
  if (is_academic_manager($me)) return;
  $t = idx_table('Teachers')[str($teacherId)] ?? null;
  if ($me['role'] === 'dept' && $t && (string)$t['department_id'] === (string)$me['department_id']) return;
  if ($me['role'] === 'teacher' && (string)$me['teacher_id'] === str($teacherId)) throw new Exception('ครูดูใบเบิกของตัวเองได้ แต่แก้ไขต้องให้ตัวแทนแผนก');
  throw new Exception('จัดการได้เฉพาะครูในแผนกของตัวเอง');
}

/**
 * สอนแทน/สอนชดเชย: ครูทำรายการได้เมื่อเป็นครูผู้สอนเดิมหรือครูผู้สอนแทนของรายการนั้น
 * (ครูที่ลาบางครั้งบันทึกเองไม่ได้ ครูผู้สอนแทนจึงบันทึกได้) ส่วนวิชาการแผนกจัดการได้เมื่อครูฝ่ายใดฝ่ายหนึ่งอยู่ในแผนก
 */
function assert_ot_sub_owner(array $me, $originalTeacherId, $teacherId = ''): void {
  $ids = array_values(array_unique(array_filter([str($originalTeacherId), str($teacherId)], fn($x) => $x !== '')));
  if ($me['role'] === 'teacher') {
    if (js_true($me['teacher_id'] ?? '') && in_array((string)$me['teacher_id'], $ids, true)) return;
    throw new Exception('ครูทำรายการได้เฉพาะคาบที่ตนเองเป็นครูผู้สอนเดิมหรือครูผู้สอนแทน');
  }
  $err = null;
  foreach ($ids ?: [''] as $id) { try { assert_ot_teacher($me, $id); return; } catch (Exception $e) { $err = $err ?: $e; } }
  throw $err;
}

/** ใบเบิกที่ล็อกแล้วอ้างอิงรายการนี้อยู่ ครูจึงแก้ไม่ได้ ต้องให้วิชาการแผนกหรือผู้ดูแลจัดการ */
function assert_ot_sub_claims_open(array $me, $roundId, array $teacherIds): void {
  if ($me['role'] !== 'teacher') return;
  foreach ($teacherIds as $tid) assert_claim_open($roundId, $tid);
}

function ot_claim_row($roundId, $teacherId): ?array {
  foreach (readTable('OtClaims') as $x) if ((string)$x['round_id'] === str($roundId) && (string)$x['teacher_id'] === str($teacherId)) return $x;
  return null;
}

function assert_claim_open($roundId, $teacherId): void {
  $c = ot_claim_row($roundId, $teacherId);
  if ($c && $c['status'] !== 'draft' && $c['status'] !== '') throw new Exception('ใบเบิกนี้ล็อกแล้ว — ผู้ดูแลต้องปลดล็อกก่อน');
}

function ot_ctx(array $round): array {
  $plans = idx_table('Plans'); $courses = idx_table('Courses');
  $sessions = array_map(function ($s) use ($plans, $courses) {
    $s['workplace'] = sched_is_workplace($s, ['plans' => $plans, 'courses' => $courses]);
    return $s;
  }, sem_sessions($round['semester_id']));
  return [
    'settings' => readSettings(),
    'sessions' => $sessions,
    'groups' => idx_table('Groups'), 'courses' => idx_table('Courses'),
    'absences' => array_values(array_filter(readTable('OtAbsences'), fn($a) => (string)$a['round_id'] === (string)$round['id'])),
    'blocked' => array_values(array_filter(readTable('OtBlocked'), fn($b) => $b['round_id'] === '' || (string)$b['round_id'] === (string)$round['id'])),
    'subs' => ot_subs_with_reports(array_values(array_filter(readTable('OtSubs'), fn($r) => (string)$r['round_id'] === (string)$round['id']))),
    'perHead' => readTable('OtPerHead'),
    'schemes' => array_map('ot_scheme', readTable('OtSchemes')),
  ];
}

function ot_teacher_schemes(array $teacher, array $C): array {
  $ids = sched_ids($teacher['ot_scheme_ids'] ?? '');
  return array_values(array_filter($C['schemes'], fn($s) => in_array((string)$s['id'], $ids, true)));
}

/** สิทธิ์คงเหลือของครูผู้สอนเดิม สำหรับรายการสอนแทนในสัปดาห์นั้น */
function ot_sub_quota(array $round, array $C, int $weekIndex, array $weekDates): array {
  $q = [];
  $teachers = idx_table('Teachers');
  foreach ($C['subs'] as $r) {
    if ($r['type'] !== 'sub' || !in_array(substr((string)$r['date'], 0, 10), $weekDates, true)) continue;
    $orig = $teachers[$r['original_teacher_id']] ?? null;
    if (!$orig) continue;
    $cap = ot_personal_cap($orig, $C['settings'], $round['start_date'])['cap'];
    $oc = ot_claim_row($round['id'], $orig['id']);
    $used = 0;
    if ($oc && js_true($oc['summary'])) {
      $sm = json_decode($oc['summary'], true);
      $used = $sm['weeks'][$weekIndex]['claimHours'] ?? 0;
    }
    $schemes = ot_teacher_schemes($orig, $C);
    if ($schemes) $cap = min($cap, max(array_map(fn($s) => $s['total_cap'] ?: $cap, $schemes)));
    $q[$r['id']] = max(0, min(num($r['length']), $cap - $used));
  }
  return $q;
}

/** ยอดอ้างอิงแบบวันหยุด = แบบ ปวช. ระดับเดียวที่ครูมี × เพดาน */
function ot_ref_amount(array $teacher, array $C, $cap) {
  foreach (ot_teacher_schemes($teacher, $C) as $s) {
    if ($s['levels']['vc']['enabled'] && !$s['levels']['vs']['enabled'] && !$s['levels']['bd']['enabled']) {
      return min($s['total_cap'] ?: $cap, $cap, $s['levels']['vc']['max'] ?: $cap) * $s['levels']['vc']['rate'];
    }
  }
  return 0;
}

/** ใช้ฐานสัปดาห์เดียวกับงบหน้า: วันเปิดภาคเรียน หรือรอบแรกถ้ายังไม่ตั้งวันเปิด */
function ot_round_week_start(array $round): string {
  $sem = idx_table('Semesters')[(string)$round['semester_id']] ?? [];
  $start = substr((string)($sem['start_date'] ?? ''), 0, 10);
  if ($start !== '') return $start;
  $start = (string)$round['start_date'];
  foreach (readTable('OtRounds') as $r) {
    if ((string)$r['semester_id'] === (string)$round['semester_id'] && $r['start_date'] !== '') $start = min($start, (string)$r['start_date']);
  }
  return $start;
}

/** ข้อมูลทั้งหมดสำหรับหน้าเลือกชั่วโมงเบิกของครู 1 คน */
function ot_teacher_data(array $me, $roundId, $teacherId): array {
  if ($me['role'] === 'teacher' && (string)$me['teacher_id'] !== str($teacherId)) throw new Exception('ดูได้เฉพาะใบเบิกของตัวเอง');
  $teachers = idx_table('Teachers');
  $t = $teachers[str($teacherId)] ?? null;
  if ($me['role'] === 'dept' && $t && (string)$t['department_id'] !== (string)$me['department_id']) throw new Exception('ดูได้เฉพาะใบเบิกของครูในแผนกตัวเอง');
  $round = idx_table('OtRounds')[str($roundId)] ?? null;
  if (!$round) throw new Exception('ไม่พบรอบการเบิก');
  if (!$t) throw new Exception('ไม่พบครู');
  $round['week_start_date'] = ot_round_week_start($round);
  $C = ot_ctx($round);
  $weeks = ot_hours_for(['settings' => $C['settings'], 'teacher' => $t, 'round' => $round, 'sessions' => $C['sessions'], 'groups' => $C['groups'], 'courses' => $C['courses'], 'absences' => $C['absences'], 'blocked' => $C['blocked'], 'subs' => $C['subs']]);
  foreach ($weeks as &$w) $w['subQuota'] = ot_sub_quota($round, $C, $w['index'], $w['dates']);
  unset($w);
  $row = ot_claim_row($roundId, $teacherId);
  $pc = ot_personal_cap($t, $C['settings'], $round['start_date']);
  $tid = str($teacherId);
  return [
    'round' => $round, 'teacher' => $t, 'weeks' => $weeks, 'cap' => $pc['cap'], 'capNote' => $pc['note'],
    'schemes' => ot_teacher_schemes($t, $C), 'allSchemes' => $C['schemes'], 'perHead' => $C['perHead'],
    'claim' => $row ? ['id' => $row['id'], 'scheme_id' => $row['scheme_id'], 'weeks' => js_true($row['weeks']) ? json_decode($row['weeks']) : new stdClass(), 'status' => js_true($row['status']) ? $row['status'] : 'draft', 'locked_by' => $row['locked_by'], 'locked_at' => $row['locked_at']] : null,
    'absences' => array_values(array_filter($C['absences'], fn($a) => (string)$a['teacher_id'] === $tid || $a['teacher_id'] === '*')),
    'subs' => array_values(array_filter($C['subs'], fn($r) => (string)$r['teacher_id'] === $tid || (string)$r['original_teacher_id'] === $tid)),
    'refAmount' => ot_ref_amount($t, $C, $pc['cap']),
  ];
}

function api_otTeacherData($token = '', $roundId = '', $teacherId = '') {
  $me = auth_user($token);
  $d = ot_teacher_data($me, $roundId, $teacherId);
  foreach ($d['weeks'] as &$w) $w['subQuota'] = (object)$w['subQuota'];
  unset($w);
  return $d;
}

/** คำนวณสรุปทั้งรอบ (ใช้ทั้งตอนบันทึกและตอนล็อก) */
function ot_evaluate(array $data, $schemeId, array $weeksSel): array {
  $sch = null;
  foreach ($data['allSchemes'] as $s) if ((string)$s['id'] === str($schemeId)) { $sch = $s; break; }
  if (!$sch) throw new Exception('เลือกแบบการเบิกก่อน');
  $out = ['weeks' => [], 'hours' => 0, 'amount' => 0, 'errors' => [], 'byLevel' => ['vc' => 0, 'vs' => 0, 'bd' => 0], 'perHeadAmount' => 0];
  $courses = idx_table('Courses');
  foreach ($data['weeks'] as $w) {
    $ws = (array)($weeksSel[$w['index']] ?? []);
    $r = ot_eval_week($w['items'], (array)($ws['sel'] ?? []), (array)($ws['ph'] ?? []), $sch, $data['cap'], ['subQuota' => $w['subQuota'], 'perHead' => $data['perHead'], 'courses' => $courses, 'refAmount' => $data['refAmount']]);
    $out['weeks'][$w['index']] = ['claimHours' => $r['claimHours'], 'amount' => $r['amount'], 'paid' => $r['paid'], 'levels' => $r['levels'], 'errors' => $r['errors'], 'warnings' => $r['warnings']];
    $out['hours'] += $r['claimHours']; $out['amount'] += $r['amount']; $out['perHeadAmount'] += $r['perHeadAmount'];
    foreach (OT_LEVELS as $l) $out['byLevel'][$l] += $r['paid'][$l] ?? 0;
    foreach ($r['errors'] as $e) $out['errors'][] = 'สัปดาห์ที่ ' . ($w['number'] ?? $w['index']) . ': ' . $e;
  }
  return $out;
}

/** แปลงค่าที่เลือกเป็น JSON โดยคงรูปแบบ {} ไว้แม้ไม่มีข้อมูล */
function ot_weeks_json(array $weeks): string {
  if (!$weeks) return '{}';
  $o = new stdClass();
  foreach ($weeks as $k => $w) {
    $w = (array)$w;
    foreach (['sel', 'ph'] as $f) if (array_key_exists($f, $w)) $w[$f] = (object)(array)$w[$f];
    $o->{(string)$k} = (object)$w;
  }
  return json_encode($o, JSON_UNESCAPED_UNICODE);
}

function api_otSaveClaim($token = '', $roundId = '', $teacherId = '', $payload = [], $lock = false) {
  $me = auth_user($token);
  // ครูบันทึกและยืนยัน/ล็อกใบเบิกของตัวเองได้ วิชาการแผนกรวบรวมข้อมูลไปเสนอเบิก
  if (!($me['role'] === 'teacher' && (string)$me['teacher_id'] === str($teacherId))) {
    if (USER_ROLES[$me['role']] < USER_ROLES['dept']) throw new Exception('ไม่มีสิทธิ์ทำรายการนี้');
    assert_ot_teacher($me, $teacherId);
  }
  $payload = (array)$payload;
  return with_lock(function () use ($me, $roundId, $teacherId, $payload, $lock) {
    $data = ot_teacher_data($me, $roundId, $teacherId);
    if ($data['claim'] && $data['claim']['status'] !== 'draft') throw new Exception('ใบเบิกนี้ล็อกแล้ว');
    $weeks = (array)($payload['weeks'] ?? []);
    $ev = ot_evaluate($data, $payload['scheme_id'] ?? '', $weeks);
    if (js_true($lock) && $ev['errors']) return ['ok' => false, 'errors' => $ev['errors'], 'summary' => $ev];
    $rows = readTable('OtClaims');
    $i = null;
    foreach ($rows as $k => $x) if ((string)$x['round_id'] === str($roundId) && (string)$x['teacher_id'] === str($teacherId)) { $i = $k; break; }
    if ($i === null) { $rows[] = ['id' => new_id(), 'round_id' => $roundId, 'teacher_id' => $teacherId]; $i = count($rows) - 1; }
    $rows[$i] = array_merge($rows[$i], [
      'scheme_id' => $payload['scheme_id'], 'weeks' => ot_weeks_json($weeks), 'hours' => $ev['hours'], 'amount' => $ev['amount'],
      'summary' => json_encode($ev, JSON_UNESCAPED_UNICODE), 'updated_by' => $me['name'], 'updated_at' => now_dt(), 'status' => js_true($lock) ? 'locked' : 'draft',
    ]);
    if (js_true($lock)) { $rows[$i]['locked_by'] = $me['name']; $rows[$i]['locked_at'] = now_dt(); }
    writeTable('OtClaims', $rows);
    log_action($me, js_true($lock) ? 'ล็อกใบเบิก' : 'บันทึกใบเบิก', ($data['teacher']['name'] ?: $teacherId) . ' · ' . $ev['hours'] . ' ชม. · ' . $ev['amount'] . ' บาท');
    return ['ok' => true, 'errors' => $ev['errors'], 'summary' => $ev];
  });
}

function api_otUnlockClaim($token = '', $roundId = '', $teacherId = '') {
  $me = auth_user($token, 'curriculum');
  return with_lock(function () use ($me, $roundId, $teacherId) {
    $t = idx_table('Teachers')[str($teacherId)] ?? null;
    foreach (readTable('OtSubmissions') as $s) {
      if ((string)$s['round_id'] === str($roundId) && $t && (string)$s['department_id'] === (string)$t['department_id'] && $s['status'] === 'submitted') {
        throw new Exception('ใบเบิกอยู่ในใบสรุปที่เสนอเบิกแล้ว — ยกเลิกการเสนอเบิกก่อน');
      }
    }
    $rows = readTable('OtClaims');
    foreach ($rows as $k => $x) {
      if ((string)$x['round_id'] === str($roundId) && (string)$x['teacher_id'] === str($teacherId)) { $rows[$k]['status'] = 'draft'; writeTable('OtClaims', $rows); break; }
    }
    log_action($me, 'ปลดล็อกใบเบิก', $teacherId);
    return true;
  });
}

/**
 * ล็อก/ปลดล็อกใบเบิกหลายคนในครั้งเดียว (งานพัฒนาหลักสูตรฯ / ผู้ดูแลระบบ) โดยไม่ต้องเปิดใบเบิกทีละคน
 *  ล็อก: ใช้ชั่วโมงที่ครูบันทึกไว้ ตรวจตามกติกาใหม่ก่อน ถ้าผิดกติกาหรือยังไม่บันทึกใบเบิก จะข้ามและแจ้งเหตุผล
 *  ปลดล็อก: ข้ามแผนกที่บันทึกเสนอเบิกรอบนี้แล้ว (ต้องยกเลิกการเสนอเบิกก่อน)
 *  คืน [{teacher_id, name, ok, msg}]
 */
function api_otBulkLock($token = '', $roundId = '', $teacherIds = [], $action = '') {
  $me = auth_user($token, 'curriculum');
  if (!in_array($action, ['lock', 'unlock'], true)) throw new Exception('คำสั่งไม่ถูกต้อง');
  $round = idx_table('OtRounds')[str($roundId)] ?? null;
  if (!$round) throw new Exception('ไม่พบรอบการเบิก');
  $ids = array_values(array_unique(array_filter(array_map('str', (array)$teacherIds))));
  if (!$ids) throw new Exception('เลือกครูอย่างน้อย 1 คน');
  if (count($ids) > 500) throw new Exception('เลือกได้ครั้งละไม่เกิน 500 คน');
  return with_lock(function () use ($me, $roundId, $ids, $action) {
    $teachers = idx_table('Teachers');
    $submitted = [];
    foreach (readTable('OtSubmissions') as $s) if ((string)$s['round_id'] === str($roundId) && $s['status'] === 'submitted') $submitted[(string)$s['department_id']] = true;
    $out = []; $done = 0;
    foreach ($ids as $tid) {
      $t = $teachers[$tid] ?? null;
      $res = ['teacher_id' => $tid, 'name' => $t['name'] ?? $tid, 'ok' => false, 'msg' => ''];
      if (!$t) { $res['msg'] = 'ไม่พบครู'; $out[] = $res; continue; }
      $rows = readTable('OtClaims');
      $i = null;
      foreach ($rows as $k => $x) if ((string)$x['round_id'] === str($roundId) && (string)$x['teacher_id'] === $tid) { $i = $k; break; }
      $status = $i === null ? 'none' : ((string)$rows[$i]['status'] ?: 'draft');
      if ($action === 'unlock') {
        if ($status !== 'locked') { $res['msg'] = $status === 'none' ? 'ยังไม่ได้บันทึกใบเบิก' : 'ยังไม่ได้ล็อกอยู่แล้ว'; $out[] = $res; continue; }
        if (isset($submitted[(string)$t['department_id']])) { $res['msg'] = 'แผนกเสนอเบิกรอบนี้แล้ว — ยกเลิกการเสนอเบิกก่อน'; $out[] = $res; continue; }
        $rows[$i]['status'] = 'draft';
        writeTable('OtClaims', $rows);
        $res['ok'] = true; $res['msg'] = 'ปลดล็อกแล้ว'; $done++;
        $out[] = $res; continue;
      }
      if ($status === 'locked') { $res['msg'] = 'ล็อกอยู่แล้ว'; $out[] = $res; continue; }
      if ($status === 'none' || !js_true($rows[$i]['scheme_id'] ?? '')) { $res['msg'] = 'ยังไม่ได้บันทึกใบเบิก — ครูต้องเลือกชั่วโมงก่อน'; $out[] = $res; continue; }
      try {
        $data = ot_teacher_data($me, $roundId, $tid);
        $weeks = js_true($rows[$i]['weeks'] ?? '') ? (json_decode((string)$rows[$i]['weeks'], true) ?: []) : [];
        $ev = ot_evaluate($data, $rows[$i]['scheme_id'], $weeks);
      } catch (Exception $e) { $res['msg'] = $e->getMessage(); $out[] = $res; continue; }
      if ($ev['errors']) { $res['msg'] = 'ผิดกติกา ' . count($ev['errors']) . ' รายการ เช่น ' . $ev['errors'][0]; $out[] = $res; continue; }
      $rows[$i] = array_merge($rows[$i], [
        'hours' => $ev['hours'], 'amount' => $ev['amount'], 'summary' => json_encode($ev, JSON_UNESCAPED_UNICODE),
        'status' => 'locked', 'locked_by' => $me['name'], 'locked_at' => now_dt(),
      ]);
      writeTable('OtClaims', $rows);
      $res['ok'] = true; $res['msg'] = 'ล็อกแล้ว · ' . $ev['hours'] . ' ชม. · ' . number_format($ev['amount'], 2) . ' บาท'; $done++;
      $out[] = $res;
    }
    if ($done) log_action($me, $action === 'lock' ? 'ล็อกใบเบิกหลายคน' : 'ปลดล็อกใบเบิกหลายคน', str($roundId) . ' · ' . $done . ' คน');
    return $out;
  });
}

// ---------------- สอนแทน / สอนชดเชย (ระเบียบข้อ 8) ----------------
/**
 * - วิชาฝึกงาน/ทวิภาคี ห้ามสอนชดเชย/สอนแทน (ข้อ 6)
 * - สอนแทน: ชั่วโมงต้องไม่เกินสิทธิ์คงเหลือของครูผู้สอนเดิม และรวมกับชั่วโมงเบิกของผู้สอนแทนไม่เกินเพดาน
 * - สอนชดเชยกรณีไปราชการ: ต้องแนบรายงานผลการสอนภายใน 7 วัน
 */
function api_otSaveSub($token = '', $rec = []) {
  $me = auth_user($token);
  $rec = (array)$rec;
  $recId = $rec['id'] ?? '';
  if (js_true($recId)) {
    $all = readTable('OtSubs');
    $i0 = find_row($all, $recId);
    if ($i0 !== null) {
      assert_ot_sub_owner($me, $all[$i0]['original_teacher_id'], $all[$i0]['teacher_id']); // ตรวจจากแถวเดิมก่อนเขียนทับ
      assert_ot_sub_claims_open($me, $all[$i0]['round_id'], [$all[$i0]['original_teacher_id'], $all[$i0]['teacher_id']]);
    }
  }
  $origId = $rec['original_teacher_id'] ?? '';
  assert_ot_sub_owner($me, $origId, ($rec['type'] ?? '') === 'makeup' ? $origId : ($rec['teacher_id'] ?? ''));
  // สอนชดเชยแบ่งคาบได้: parts = [{date, start, length}] แต่ละช่วงบันทึกเป็นรายการแยก ผ่านเกณฑ์เดิมทุกข้อทีละช่วง
  // ช่วงใดไม่ผ่านให้ยกเลิกทั้งชุด (คืนข้อมูลเดิม) ใช้ได้เฉพาะตอนบันทึกใหม่ การแก้ไขแก้ทีละรายการ
  $parts = ($rec['type'] ?? '') === 'makeup' && !js_true($recId) && is_array($rec['parts'] ?? null) ? array_values((array)$rec['parts']) : [];
  if (count($parts) > 1) {
    return with_lock(function () use ($me, $rec, $origId, $parts) {
      $backup = readTable('OtSubs');
      $ids = []; $warnings = [];
      try {
        foreach ($parts as $i => $p) {
          $p = (array)$p;
          $one = array_merge($rec, ['date' => $p['date'] ?? '', 'start' => $p['start'] ?? '', 'length' => $p['length'] ?? '']);
          if (is_array($p['groups'] ?? null)) $one['groups'] = $p['groups'];
          unset($one['parts']);
          if (!js_true($one['date']) || !js_true($one['start']) || num($one['length']) < 1) throw new Exception('ช่วงที่ ' . ($i + 1) . ': ระบุวันที่ คาบเริ่ม และจำนวนคาบที่สอนชดเชย');
          try { $r = ot_save_sub_one($me, $one, '', $origId); }
          catch (Exception $e) { throw new Exception('ช่วงที่ ' . ($i + 1) . ': ' . $e->getMessage()); }
          $ids[] = $r['id']; $warnings = array_merge($warnings, $r['warnings']);
        }
      } catch (Exception $e) { writeTable('OtSubs', $backup); throw $e; }
      return ['ok' => true, 'warnings' => $warnings, 'id' => $ids[0] ?? '', 'ids' => $ids];
    });
  }
  if (count($parts) === 1) {
    $p0 = (array)$parts[0];
    $rec = array_merge($rec, ['date' => $p0['date'] ?? '', 'start' => $p0['start'] ?? '', 'length' => $p0['length'] ?? '']);
    if (is_array($p0['groups'] ?? null)) $rec['groups'] = $p0['groups'];
  }
  return with_lock(function () use ($me, $rec, $recId, $origId) { return ot_save_sub_one($me, $rec, $recId, $origId); });
}

/**
 * คาบที่สอนชดเชยต้องว่างตรงกันทั้งครูและนักเรียน (ทุกกลุ่มของคาบเรียนรวม) คืนข้อความปัญหา หรือว่าง = ว่างตรงกัน
 * วันที่ไม่มีตารางเรียน (เสาร์ อาทิตย์ หรือวันที่ไม่ได้เปิดจัดตาราง) ถือว่าว่างตามตาราง
 * ส่วนการชนกับสอนแทน/สอนชดเชยรายการอื่นตรวจใน ot_sub_conflict ตามเดิม
 */
function ot_makeup_busy(array $joint, string $tid, string $date, int $start, int $length, array $ctx): string {
  if ($start < 1 || $start + $length - 1 > $ctx['periods']) return 'คาบสอนชดเชยเกินจำนวนคาบต่อวัน';
  $day = ot_dow(ot_parse($date));
  if (!in_array($day, $ctx['days'], true)) return '';
  $groups = array_map(fn($x) => (string)$x['group_id'], $joint);
  $sessions = sem_sessions($joint[0]['semester_id'] ?? '');
  $when = ' วันที่ ' . ot_th_date($date) . ' คาบ ';
  for ($p = $start; $p < $start + $length; $p++) {
    $at = $when . period_no($p);
    if (in_array($p, $ctx['lunch'], true)) return 'ทับเวลาพักกลางวัน' . $at;
    if (isset($ctx['locked'][$day . '-' . $p])) return 'ทับชั่วโมงที่ล็อกไว้ (' . $ctx['locked'][$day . '-' . $p] . ')' . $at;
    if (isset($ctx['teachers'][$tid]['un'][$day . '-' . $p])) return 'ครูไม่ว่าง (PLC หรือเวลาที่ไม่ว่าง)' . $at;
    foreach ($sessions as $x) {
      if (num($x['day']) !== $day || $p < num($x['start']) || $p >= num($x['start']) + num($x['length'])) continue;
      if (in_array($tid, sched_ids($x['teacher_ids']), true)) return 'ครูมีคาบสอน ' . sched_clabel($x, $ctx) . ' กลุ่ม ' . sched_glabel($x, $ctx) . $at;
      if (in_array((string)$x['group_id'], $groups, true)) return 'นักเรียนกลุ่ม ' . sched_glabel($x, $ctx) . ' มีเรียนวิชา ' . sched_clabel($x, $ctx) . $at;
    }
  }
  return '';
}

/** บันทึกสอนแทน/สอนชดเชย 1 รายการ (เรียกภายใน with_lock) */
function ot_save_sub_one(array $me, array $rec, $recId, $origId): array {
    $round = idx_table('OtRounds')[str($rec['round_id'] ?? '')] ?? null;
    if (!$round) throw new Exception('ไม่พบรอบการเบิก');
    $s = null;
    foreach (readTable('Sessions') as $x) if ((string)$x['id'] === str($rec['session_id'] ?? '')) { $s = $x; break; }
    if (!$s) throw new Exception('เลือกคาบที่ต้องการสอนแทน/ชดเชย');
    $ctx = sched_ctx_now();
    if (sched_is_workplace($s, $ctx)) throw new Exception('วิชาที่จัดในช่วงฝึกงาน/ทวิภาคี ไม่อนุญาตให้สอนชดเชยหรือสอนแทน (ระเบียบข้อ 6)');
    if (!in_array(str($origId), sched_ids($s['teacher_ids']), true)) throw new Exception('ครูผู้สอนเดิมไม่ได้สอนคาบนี้');
    $od = substr(str(js_true($rec['original_date'] ?? '') ? $rec['original_date'] : ($rec['date'] ?? '')), 0, 10);
    if (ot_dow(ot_parse($od)) !== num($s['day'])) throw new Exception('วันที่ของคาบเดิมไม่ตรงกับวันในตาราง (' . (DAY_NAMES[num($s['day'])] ?? '') . ')');
    if ($od < $round['start_date'] || $od > $round['end_date']) throw new Exception('วันที่อยู่นอกรอบการเบิก');
    $type = ($rec['type'] ?? '') === 'makeup' ? 'makeup' : 'sub';
    $teacherId = $type === 'makeup' ? $origId : ($rec['teacher_id'] ?? '');
    if (!js_true($teacherId)) throw new Exception('เลือกครูผู้สอนแทน');
    if ($type === 'sub' && str($teacherId) === str($origId)) throw new Exception('ครูผู้สอนแทนต้องไม่ใช่คนเดิม');
    assert_ot_sub_claims_open($me, $round['id'], [$origId, $teacherId]);
    $date = substr(str($type === 'makeup' ? ($rec['date'] ?? '') : $od), 0, 10);
    $start = $type === 'makeup' ? num($rec['start'] ?? 0) : num(js_true($rec['start'] ?? '') ? $rec['start'] : $s['start']);
    $length = num(js_true($rec['length'] ?? '') ? $rec['length'] : $s['length']);
    if ($length > num($s['length'])) throw new Exception('จำนวนคาบเกินคาบเดิม');
    // คาบเรียนรวม (หลายกลุ่ม วิชา ห้อง เวลาเดียวกัน) บันทึกครบทุกกลุ่มในครั้งเดียว
    // รายการเดิมของชุดนี้ (ตอนแก้ไข) หรือที่เคยลงไว้กลุ่มเดียว นำมาแก้ร่วมกันแทนการสร้างซ้ำ
    $rows = readTable('OtSubs');
    [$joint, $bySession, $oldBatch, $skip] = ot_sub_plan($rows, $recId, $s, str($origId), $type, $od, str($teacherId), $start, $length, $date, ot_rec_groups($rec, $type));
    $s = $joint[0]; // สอนชดเชยแยกกลุ่ม: คาบตัวแทนเป็นกลุ่มแรกที่เลือก
    foreach ($joint as $js) {
      $clash = ot_sub_conflict($skip, $js, $od, $type, $start, $length, $date, $teacherId);
      if ($clash !== '') throw new Exception($clash);
    }
    if ($type === 'makeup') {
      // ตรวจครู/นักเรียนว่างเฉพาะรายการใหม่ หรือรายการที่เปลี่ยนวันเวลาสอนชดเชย รายการเดิมที่แก้อย่างอื่นไม่ถูกบล็อก
      $old = js_true($recId) ? ($rows[find_row($rows, str($recId)) ?? -1] ?? null) : null;
      $moved = !$old || substr((string)$old['date'], 0, 10) !== $date || num($old['start']) !== $start || num($old['length']) !== $length;
      if ($moved) {
        $busy = ot_makeup_busy($joint, str($teacherId), $date, $start, $length, $ctx);
        if ($busy !== '') throw new Exception('เวลาสอนชดเชยไม่ว่างตรงกัน: ' . $busy . ' — กรุณาเลือกวันหรือคาบที่ครูและนักเรียนว่างตรงกัน');
      }
    }
    $warnings = [];
    if ($type === 'sub') {
      // ตรวจเพดานคงเหลือทั้งสองฝ่าย (Quota Check)
      $C = ot_ctx($round);
      $teachers = idx_table('Teachers');
      $orig = $teachers[str($origId)] ?? null; $subT = $teachers[str($teacherId)] ?? null;
      if (!$orig || !$subT) throw new Exception('ไม่พบครู');
      $w = null;
      foreach (ot_weeks_of($round) as $x) if (in_array($date, $x['dates'], true)) { $w = $x; break; }
      $origCap = ot_personal_cap($orig, $C['settings'], $round['start_date'])['cap'];
      $subCap = ot_personal_cap($subT, $C['settings'], $round['start_date'])['cap'];
      $usedIn = function ($tid) use ($round, $w) {
        $c = ot_claim_row($round['id'], $tid);
        if (!$c || !js_true($c['summary'])) return 0;
        $sm = json_decode($c['summary'], true);
        return $sm['weeks'][$w['index']]['claimHours'] ?? 0;
      };
      $otherSubs = 0; $seen = [];
      foreach ($C['subs'] as $r) {
        if (in_array((string)$r['id'], $skip, true) || $r['type'] !== 'sub' || (string)$r['teacher_id'] !== str($teacherId) || !in_array(substr((string)$r['date'], 0, 10), $w['dates'], true) || $r['status'] === 'cancelled') continue;
        // คาบเรียนรวมลงไว้หลายแถว (แถวละกลุ่ม) แต่สอนจริงชั่วโมงเดียว
        $jk = substr((string)$r['date'], 0, 10) . '|' . $r['start'] . '|' . $r['length'] . '|' . $r['course_id'];
        if (isset($seen[$jk])) continue;
        $seen[$jk] = true; $otherSubs += num($r['length']);
      }
      $origLeft = $origCap - $usedIn($orig['id']); $subLeft = $subCap - $usedIn($subT['id']) - $otherSubs;
      $busy = [];
      for ($pp = $start; $pp < $start + $length; $pp++) if (ot_own_session_at(readTable('Sessions'), str($teacherId), num($s['day']), $pp, (string)$s['id'])) $busy[] = period_no($pp);
      if ($busy) $warnings[] = 'ครูผู้สอนแทนมีคาบสอนของตนเองในคาบที่ ' . implode(', ', $busy) . ' — บันทึกเป็นดูแลแทนได้ แต่นำคาบนั้นมาเบิกไม่ได้ (เบิกได้เฉพาะคาบที่ตารางว่าง)';
      if ($length > $origLeft) $warnings[] = 'สิทธิ์คงเหลือของครูผู้สอนเดิมในสัปดาห์นี้ ' . max(0, $origLeft) . ' ชม. — เบิกสอนแทนได้ไม่เกินนี้';
      // ครูไม่ควรเห็นตัวเลขสิทธิ์เบิกของครูคนอื่น
      if ($length > $subLeft) $warnings[] = $me['role'] === 'teacher' ? 'ชั่วโมงนี้เกินสิทธิ์คงเหลือของครูผู้สอนแทน กรุณาตรวจสอบกับวิชาการแผนก' : 'ครูผู้สอนแทนมีสิทธิ์คงเหลือ ' . max(0, $subLeft) . ' ชม. (รวมแล้วต้องไม่เกิน ' . $subCap . ' ชม./สัปดาห์)';
    }
    $days = num(readSettings()['ot_makeup_report_days'] ?? 7) ?: 7;
    $due = '';
    if ($type === 'makeup') {
      // สอนชดเชยทำได้ทั้งก่อนหรือหลังวันที่ขาดสอน (ไปราชการ)
      $due = ot_ymd(ot_parse($date)->modify('+' . $days . ' day'));
    }
    $newId = ''; $used = [];
    foreach ($joint as $js) {
      $k = $bySession[(string)$js['id']] ?? null;
      if ($k === null) { $rows[] = ['id' => new_id(), 'created_by' => $me['name'], 'created_at' => now_dt(), 'report_done' => false, 'status' => 'active']; $k = count($rows) - 1; }
      $used[] = $k;
      $rows[$k] = array_merge($rows[$k], [
        'round_id' => $rec['round_id'], 'type' => $type, 'reason' => $rec['reason'] ?? '', 'original_teacher_id' => $origId, 'teacher_id' => $teacherId,
        'session_id' => $js['id'], 'group_id' => $js['group_id'], 'course_id' => $js['course_id'], 'original_date' => $od, 'date' => $date,
        'start' => $start, 'length' => $length, 'report_due' => $due, 'note' => $rec['note'] ?? '',
      ]);
      if ((string)$js['id'] === (string)$s['id']) $newId = $rows[$k]['id'];
    }
    // แก้ไขแล้วเปลี่ยนไปคาบอื่น: แถวของกลุ่มเรียนรวมเดิมที่ไม่ได้ใช้แล้วให้ยกเลิก
    foreach ($oldBatch as $k) if (!in_array($k, $used, true)) $rows[$k]['status'] = 'cancelled';
    writeTable('OtSubs', $rows);
    log_action($me, $type === 'sub' ? 'บันทึกสอนแทน' : 'บันทึกสอนชดเชย', $newId . (count($joint) > 1 ? ' (เรียนรวม ' . count($joint) . ' กลุ่ม)' : ''));
    return ['ok' => true, 'warnings' => $warnings, 'id' => $newId];
}

/**
 * กันบันทึกซ้ำ คืนข้อความบอกว่าซ้ำกับใคร (ว่าง = ไม่ซ้ำ) ใช้ทั้งตอนบันทึก (ใน with_lock) และตอนตรวจล่วงหน้าในฟอร์ม
 * 1) คาบเดิม (session + วันที่คาบเดิม) ที่มีคนลงไว้แล้ว ห้ามลงทับ
 *    - สอนแทนด้วยกัน: ห้ามช่วงคาบทับกัน (แบ่งคาบยาวให้หลายคนได้ถ้าไม่ทับ)
 *    - มีสอนชดเชยเกี่ยวข้อง: ไม่รู้ว่าชดเชยช่วงไหนของคาบเดิม จึงห้ามรวมจำนวนคาบเกินคาบเดิม
 * 2) สอนชดเชย: วันเวลาที่จะสอนชดเชยต้องไม่ชนกับสอนแทน/ชดเชยอื่นของกลุ่มเรียนเดียวกันหรือครูคนเดียวกัน
 */
function ot_sub_conflict($recId, $s, $od, $type, $start, $length, $date, $teacherId) {
  // $recId: id ของรายการที่กำลังแก้ หรือหลาย id (ทุกกลุ่มของคาบเรียนรวมชุดเดียวกัน) ไม่นับเป็นรายการซ้ำ
  $skip = array_filter(array_map('strval', is_array($recId) ? $recId : [$recId]), 'js_true');
  $rows = array_values(array_filter(readTable('OtSubs'), function ($r) use ($skip) {
    return !in_array((string)$r['id'], $skip, true) && !in_array((string)$r['status'], ['cancelled', 'deleted'], true);
  }));
  $total = $length;
  foreach ($rows as $r) {
    if ((string)$r['session_id'] !== (string)$s['id'] || substr((string)($r['original_date'] ?: $r['date']), 0, 10) !== $od) continue;
    $total += num($r['length']);
    $overlap = $type === 'sub' && $r['type'] === 'sub' && ot_overlap($start, $length, num($r['start']), num($r['length']));
    if ($overlap || $total > num($s['length'])) return 'คาบเรียนนี้ของวันที่ ' . ot_th_date($od) . ' ซ้ำกับ' . ot_sub_who($r) . ' — กรุณาเปลี่ยนวันที่หรือคาบเรียนใหม่ (หากรายการเดิมผิด ให้ผู้บันทึกยกเลิกก่อน)';
  }
  if ($type === 'makeup' && js_true($date)) {
    foreach ($rows as $r) {
      if (substr((string)$r['date'], 0, 10) !== $date || !ot_overlap($start, $length, num($r['start']), num($r['length']))) continue;
      $sameGroup = (string)$r['group_id'] === (string)$s['group_id'];
      if (!$sameGroup && (string)$r['teacher_id'] !== str($teacherId)) continue;
      return 'วันเวลาสอนชดเชย ' . ot_th_date($date) . ' คาบ ' . ot_period_label($start, $length) . ' ชนกับ' . ot_sub_who($r)
        . ($sameGroup ? ' (กลุ่มเรียนเดียวกัน)' : ' (ครูคนเดียวกัน)') . ' — กรุณาเลือกวันที่หรือคาบที่สอนชดเชยใหม่';
    }
  }
  return '';
}
/** คาบเรียนรวมของครู: ทุกกลุ่มที่เรียนวิชาเดียวกัน ห้องเดียวกัน วันและคาบเดียวกัน ในภาคเรียนเดียวกัน (ตรงกับ ot_merge_joint) คาบที่เลือกอยู่ลำดับแรก */
function ot_joint_sessions(array $s, string $tid): array {
  $out = [$s];
  foreach (readTable('Sessions') as $x) {
    if ((string)$x['id'] === (string)$s['id'] || (string)$x['semester_id'] !== (string)$s['semester_id'] || num($x['day']) !== num($s['day'])
      || num($x['start']) !== num($s['start']) || num($x['length']) !== num($s['length']) || (string)$x['course_id'] !== (string)$s['course_id']
      || (string)($x['room_id'] ?? '') !== (string)($s['room_id'] ?? '') || (string)$x['group_id'] === (string)$s['group_id']) continue;
    if ($tid !== '' && !in_array($tid, sched_ids($x['teacher_ids']), true)) continue;
    $out[] = $x;
  }
  return $out;
}

/**
 * วางแผนบันทึกคาบเรียนรวม: [คาบทุกกลุ่ม, session_id => แถวเดิมที่จะเขียนทับ, แถวชุดเดิม (ตอนแก้ไข), id ที่ไม่นับเป็นรายการซ้ำ]
 * แถวเดิมมาจากชุดของรายการที่กำลังแก้ หรือรายการที่เคยลงไว้กลุ่มเดียว (ประเภท ครูเดิม วันที่คาบเดิมเดียวกัน) จึงไม่สร้างซ้ำ
 */
function ot_sub_plan(array $rows, $recId, array $s, string $origId, string $type, string $od, string $teacherId, $start, $length, string $date = '', ?array $groups = null): array {
  $joint = ot_joint_sessions($s, $origId);
  $i = js_true($recId) ? find_row($rows, $recId) : null;
  $oldBatch = $i !== null ? ot_sub_batch($rows, $i) : [];
  if ($type === 'makeup' && $groups !== null) {
    // สอนชดเชยแยกกลุ่ม: บันทึกเฉพาะกลุ่มที่เลือกของคาบเรียนรวม (กลุ่มอื่นลงวันเวลาอื่นได้)
    $joint = array_values(array_filter($joint, fn($x) => in_array((string)$x['group_id'], $groups, true)));
    if (!$joint) throw new Exception('เลือกกลุ่มเรียนที่จะสอนชดเชยอย่างน้อย 1 กลุ่ม');
  } elseif ($type === 'makeup' && $i !== null) {
    // แก้ไขรายการที่แยกกลุ่มไว้: กลุ่มที่ลงสอนชดเชยไว้แล้วในรายการอื่น (คนละวันเวลา) ไม่ดึงมาแก้ร่วม
    $mine = array_map(fn($k) => (string)$rows[$k]['session_id'], $oldBatch);
    $joint = array_values(array_filter($joint, function ($x) use ($rows, $oldBatch, $mine, $origId, $od) {
      if (in_array((string)$x['id'], $mine, true)) return true;
      foreach ($rows as $k => $r) {
        if (in_array($k, $oldBatch, true) || in_array((string)$r['status'], ['cancelled', 'deleted'], true) || $r['type'] !== 'makeup') continue;
        if ((string)$r['session_id'] === (string)$x['id'] && (string)$r['original_teacher_id'] === $origId && substr((string)($r['original_date'] ?: $r['date']), 0, 10) === $od) return false;
      }
      return true;
    }));
    if (!$joint) $joint = [$s];
  }
  $bySession = [];
  foreach ($oldBatch as $k) $bySession[(string)$rows[$k]['session_id']] = $k;
  // แก้ไขแล้วเปลี่ยนไปคาบอื่น: ใช้แถวที่กำลังแก้กับคาบใหม่ (ถ้ายังเป็นคาบเรียนรวมชุดเดิม แต่ละแถวคงอยู่กับกลุ่มของตน)
  $jointIds = array_map(fn($x) => (string)$x['id'], $joint);
  if ($i !== null && !in_array((string)$rows[$i]['session_id'], $jointIds, true)) { unset($bySession[(string)$rows[$i]['session_id']]); $bySession[(string)$s['id']] = $i; }
  foreach ($joint as $js) {
    if (isset($bySession[(string)$js['id']])) continue;
    foreach ($rows as $k => $r) {
      if (in_array((string)$r['status'], ['cancelled', 'deleted'], true) || in_array($k, $bySession, true) || (string)$r['session_id'] !== (string)$js['id'] || $r['type'] !== $type
        || (string)$r['original_teacher_id'] !== $origId || (string)$r['teacher_id'] !== $teacherId
        || substr((string)($r['original_date'] ?: $r['date']), 0, 10) !== $od || ($type === 'sub' && !ot_overlap($start, $length, num($r['start']), num($r['length'])))
        // สอนชดเชยที่แบ่งคาบ: ช่วงอื่น (คนละวัน/คาบ) เป็นรายการของตัวเอง ไม่ใช้แถวเดิมเขียนทับ
        // ใช้แถวเดิมเฉพาะเมื่อวันและคาบตรงกันทุกค่า (บันทึกช่วงเดิมซ้ำ) ถ้าทับกันบางส่วนให้ ot_sub_conflict แจ้งว่าชนกัน
        || ($type === 'makeup' && $date !== '' && (substr((string)$r['date'], 0, 10) !== $date || num($r['start']) !== num($start) || num($r['length']) !== num($length)))) continue;
      $bySession[(string)$js['id']] = $k; break;
    }
  }
  $skip = array_values(array_unique(array_map(fn($k) => (string)$rows[$k]['id'], array_merge(array_values($bySession), $oldBatch))));
  return [$joint, $bySession, $oldBatch, $skip];
}

/** กลุ่มเรียนที่เลือกสอนชดเชย (แยกกลุ่มของคาบเรียนรวม) null = ทุกกลุ่มตามเดิม */
function ot_rec_groups(array $rec, string $type): ?array {
  if ($type !== 'makeup' || !is_array($rec['groups'] ?? null)) return null;
  return array_values(array_filter(array_map('strval', $rec['groups']), 'js_true'));
}

/** แถวสอนแทน/สอนชดเชยชุดเดียวกันของคาบเรียนรวม (รวมแถว $i เอง): ครู วันที่ เวลาเดียวกัน คนละกลุ่มของคาบเรียนรวม */
function ot_sub_batch(array $rows, int $i): array {
  $r = $rows[$i];
  $s = null;
  foreach (readTable('Sessions') as $x) if ((string)$x['id'] === (string)$r['session_id']) { $s = $x; break; }
  $ids = $s ? array_map(fn($x) => (string)$x['id'], ot_joint_sessions($s, (string)$r['original_teacher_id'])) : [(string)$r['session_id']];
  $od = substr((string)($r['original_date'] ?: $r['date']), 0, 10);
  $out = [$i];
  foreach ($rows as $k => $x) {
    if ($k === $i || in_array((string)$x['status'], ['cancelled', 'deleted'], true) || !in_array((string)$x['session_id'], $ids, true)) continue;
    if ($x['type'] !== $r['type'] || (string)$x['original_teacher_id'] !== (string)$r['original_teacher_id'] || (string)$x['teacher_id'] !== (string)$r['teacher_id']) continue;
    if (substr((string)($x['original_date'] ?: $x['date']), 0, 10) !== $od || substr((string)$x['date'], 0, 10) !== substr((string)$r['date'], 0, 10)
      || num($x['start']) !== num($r['start']) || num($x['length']) !== num($r['length'])) continue;
    $out[] = $k;
  }
  return $out;
}

function ot_overlap($a, $al, $b, $bl) { return $a < $b + $bl && $b < $a + $al; }
function ot_th_date($ymd) { $p = explode('-', substr((string)$ymd, 0, 10)); return count($p) === 3 ? (int)$p[2] . '/' . (int)$p[1] . '/' . ((int)$p[0] + 543) : (string)$ymd; }
function ot_period_label($start, $length) { $a = period_no($start); $b = period_no($start + $length - 1); return $a === $b ? (string)$a : $a . '-' . $b; }
// อธิบายรายการเดิมว่าเป็นของใคร: ประเภท วิชา/กลุ่ม ครูเดิม ผู้สอน ผู้บันทึก และเวลาที่บันทึก
function ot_sub_who($r) {
  $t = idx_table('Teachers'); $c = idx_table('Courses')[(string)$r['course_id']] ?? []; $g = idx_table('Groups')[(string)$r['group_id']] ?? [];
  $orig = $t[(string)$r['original_teacher_id']]['name'] ?? '-'; $by = $t[(string)$r['teacher_id']]['name'] ?? '-';
  $txt = 'รายการ' . ($r['type'] === 'makeup' ? 'สอนชดเชย' : 'สอนแทน') . ' ' . trim(($c['code'] ?? '') . ' ' . (($g['code'] ?? '') ?: ($g['name'] ?? '')))
    . ' ของครูผู้สอนเดิม ' . $orig . ($r['type'] === 'makeup' ? ' (สอนชดเชยวันที่ ' . ot_th_date($r['date']) . ' คาบ ' . ot_period_label(num($r['start']), num($r['length'])) . ')' : ' ผู้สอนแทน ' . $by);
  if (js_true($r['created_by'] ?? '')) $txt .= ' บันทึกโดย ' . $r['created_by'];
  if (js_true($r['created_at'] ?? '')) $txt .= ' เมื่อ ' . $r['created_at'];
  return $txt;
}

// ตรวจซ้ำล่วงหน้าจากฟอร์ม (อ่านอย่างเดียว): ครูเห็นได้ว่าคาบไหนมีคนลงแล้วแม้รายการนั้นไม่ใช่ของตน
function api_otCheckSub($token = '', $rec = []) {
  auth_user($token);
  $rec = (array)$rec;
  $od = substr(str($rec['original_date'] ?? ''), 0, 10);
  $s = null;
  foreach (readTable('Sessions') as $x) if ((string)$x['id'] === str($rec['session_id'] ?? '')) { $s = $x; break; }
  $rows = readTable('OtSubs');
  $type = ($rec['type'] ?? '') === 'makeup' ? 'makeup' : 'sub';
  $teacherId = $type === 'makeup' ? str($rec['original_teacher_id'] ?? '') : str($rec['teacher_id'] ?? '');
  $start = $s ? ($type === 'makeup' ? num($rec['start'] ?? 0) : num($s['start'])) : 0;
  $length = $s ? num(js_true($rec['length'] ?? '') ? $rec['length'] : $s['length']) : 0;
  // รายการชุดเดียวกัน (กำลังแก้ หรือคาบเรียนรวมกลุ่มอื่นที่จะบันทึกร่วม) ไม่นับว่ามีคนลงแล้ว
  $joint = []; $skip = array_filter([str($rec['id'] ?? '')]);
  $mkDate = $type === 'makeup' && js_true($rec['start'] ?? '') ? substr(str($rec['date'] ?? ''), 0, 10) : '';
  $groups = ot_rec_groups($rec, $type);
  try {
    if ($s && $od !== '') [$joint, , , $skip] = ot_sub_plan($rows, $rec['id'] ?? '', $s, str($rec['original_teacher_id'] ?? ''), $type, $od, $teacherId, $start, $length, $mkDate, $groups);
  } catch (Exception $e) { return ['msg' => $e->getMessage(), 'taken' => []]; }
  $taken = [];
  if ($od !== '') {
    $t = idx_table('Teachers');
    foreach ($rows as $r) {
      if (in_array((string)$r['status'], ['cancelled', 'deleted'], true) || in_array((string)$r['id'], $skip, true)) continue;
      if (substr((string)($r['original_date'] ?: $r['date']), 0, 10) !== $od) continue;
      $taken[(string)$r['session_id']][] = ($r['type'] === 'makeup' ? 'ชดเชยโดย ' : 'สอนแทนโดย ') . ($t[(string)$r['teacher_id']]['name'] ?? '-');
    }
  }
  $msg = '';
  if ($s && $od !== '') {
    // สอนชดเชยแบ่งคาบ: ตรวจทีละช่วงตามเกณฑ์เดิม และตรวจระหว่างช่วงด้วยกันเอง (รวมไม่เกินคาบเดิม ไม่ทับกัน)
    $parts = $type === 'makeup' && !js_true($rec['id'] ?? '') && is_array($rec['parts'] ?? null) && count($rec['parts']) > 1 ? array_values((array)$rec['parts']) : null;
    if ($parts) {
      // แยกกลุ่ม: รวมคาบนับแยกรายกลุ่ม (ช่วงที่ไม่ระบุกลุ่ม = ทุกกลุ่มของคาบเรียนรวม)
      $all = array_map(fn($x) => (string)$x['group_id'], ot_joint_sessions($s, str($rec['original_teacher_id'] ?? '')));
      $sum = array_fill_keys($all, 0); $seen = [];
      foreach ($parts as $i => $p) {
        $p = (array)$p; $pd = substr(str($p['date'] ?? ''), 0, 10); $ps = num($p['start'] ?? 0); $pl = num($p['length'] ?? 0);
        $pg = ot_rec_groups($p, $type);
        foreach ($pg ?? $all as $g) if (isset($sum[$g])) $sum[$g] += $pl;
        if ($pg !== null && !$pg) { $msg = 'ช่วงที่ ' . ($i + 1) . ': เลือกกลุ่มเรียนที่จะสอนชดเชยอย่างน้อย 1 กลุ่ม'; break; }
        if ($pd === '' || !$ps || $pl < 1) continue;
        foreach ($seen as $j => $q) if ($q[0] === $pd && ot_overlap($ps, $pl, $q[1], $q[2])) { $msg = 'ช่วงที่ ' . ($i + 1) . ' ทับกับช่วงที่ ' . ($j + 1) . ' — กรุณาเปลี่ยนวันหรือคาบ'; break 2; }
        $seen[$i] = [$pd, $ps, $pl];
        $m = ot_check_one($rows, $rec, $s, $od, $type, $teacherId, $ps, $pl, $pd, false, $pg);
        if ($m !== '') { $msg = 'ช่วงที่ ' . ($i + 1) . ': ' . $m; break; }
      }
      if ($msg === '') foreach ($sum as $g => $n) if ($n > num($s['length'])) {
        $msg = 'รวมคาบที่แบ่งสอนชดเชย' . (count($sum) > 1 ? 'ของกลุ่ม ' . sched_glabel(['group_id' => $g], sched_ctx_now()) : '') . ' ' . $n . ' คาบ เกินคาบเดิม ' . num($s['length']) . ' คาบ'; break;
      }
    } else {
      $date = $type === 'makeup' ? substr(str($rec['date'] ?? ''), 0, 10) : $od;
      if ($type === 'makeup' && !js_true($rec['start'] ?? '')) $date = ''; // ยังไม่เลือกเวลาชดเชย ตรวจเฉพาะคาบเดิม
      foreach ($joint as $js) {
        $msg = ot_sub_conflict($skip, $js, $od, $type, $start, $length, $date, $teacherId);
        if ($msg !== '') break;
      }
      if ($msg === '' && $type === 'makeup' && $date !== '') $msg = ot_check_one($rows, $rec, $s, $od, $type, $teacherId, $start, $length, $date, true, $groups);
    }
  }
  return ['msg' => $msg, 'taken' => $taken];
}

/** ตรวจสอนชดเชย 1 ช่วงล่วงหน้า: ซ้ำกับรายการอื่น (เกณฑ์เดิม) และครู/นักเรียนว่างตรงกัน ($busyOnly = ตรวจเฉพาะว่างตรงกัน) */
function ot_check_one(array $rows, array $rec, array $s, string $od, string $type, string $teacherId, int $start, int $length, string $date, bool $busyOnly = false, ?array $groups = null): string {
  try { [$joint, , , $skip] = ot_sub_plan($rows, $rec['id'] ?? '', $s, str($rec['original_teacher_id'] ?? ''), $type, $od, $teacherId, $start, $length, $date, $groups); }
  catch (Exception $e) { return $e->getMessage(); }
  if (!$busyOnly) foreach ($joint as $js) {
    $m = ot_sub_conflict($skip, $js, $od, $type, $start, $length, $date, $teacherId);
    if ($m !== '') return $m;
  }
  $old = js_true($rec['id'] ?? '') ? ($rows[find_row($rows, str($rec['id'])) ?? -1] ?? null) : null;
  if ($old && substr((string)$old['date'], 0, 10) === $date && num($old['start']) === $start && num($old['length']) === $length) return '';
  $busy = ot_makeup_busy($joint, $teacherId, $date, $start, $length, sched_ctx_now());
  return $busy === '' ? '' : 'เวลาสอนชดเชยไม่ว่างตรงกัน: ' . $busy;
}

function api_otSubReport($token = '', $id = '', $link = '', $done = true) {
  $me = auth_user($token);
  return with_lock(function () use ($me, $id, $link, $done) {
    $rows = readTable('OtSubs');
    $i = find_row($rows, str($id));
    if ($i === null) throw new Exception('ไม่พบรายการ');
    assert_ot_sub_owner($me, $rows[$i]['original_teacher_id'], $rows[$i]['teacher_id']);
    // คาบเรียนรวม: แนบรายงานครั้งเดียวใช้กับทุกกลุ่มของชุดเดียวกัน
    foreach (ot_sub_batch($rows, $i) as $k) {
      $rows[$k]['report_link'] = js_true($link) ? $link : $rows[$k]['report_link'];
      $rows[$k]['report_done'] = $done !== false;
      // วันที่รายงานในระบบ: เก็บครั้งแรกที่รายงาน ยกเลิกรายงานแล้วล้างค่า
      $rows[$k]['report_at'] = $done === false ? '' : (js_true($rows[$k]['report_at'] ?? '') ? $rows[$k]['report_at'] : cell(now_dt()));
    }
    writeTable('OtSubs', $rows);
    return true;
  });
}

function api_otCancelSub($token = '', $id = '') {
  $me = auth_user($token);
  return with_lock(function () use ($me, $id) {
    $rows = readTable('OtSubs');
    $i = find_row($rows, str($id));
    if ($i === null) throw new Exception('ไม่พบรายการ');
    assert_ot_sub_owner($me, $rows[$i]['original_teacher_id'], $rows[$i]['teacher_id']);
    assert_ot_sub_claims_open($me, $rows[$i]['round_id'], [$rows[$i]['original_teacher_id'], $rows[$i]['teacher_id']]);
    // คาบเรียนรวม: ยกเลิกทุกกลุ่มของชุดเดียวกัน
    foreach (ot_sub_batch($rows, $i) as $k) $rows[$k]['status'] = 'cancelled';
    writeTable('OtSubs', $rows);
    return true;
  });
}

function api_otListSubs($token = '', $roundId = '') {
  $me = auth_user($token);
  $t = idx_table('Teachers');
  return ot_subs_with_reports(array_values(array_filter(readTable('OtSubs'), function ($r) use ($me, $t, $roundId) {
    if ((string)$r['round_id'] !== str($roundId)) return false;
    if (is_academic_manager($me)) return true;
    if ($me['role'] === 'dept') {
      foreach ([$r['original_teacher_id'], $r['teacher_id']] as $id) if (isset($t[$id]) && (string)$t[$id]['department_id'] === (string)$me['department_id']) return true;
      return false;
    }
    return (string)$r['teacher_id'] === (string)$me['teacher_id'] || (string)$r['original_teacher_id'] === (string)$me['teacher_id'];
  })));
}

/** การแจ้งเตือน: สอนชดเชยที่ยังไม่แนบรายงาน / เลยกำหนด */
function api_otAlerts($token = '') {
  $me = auth_user($token);
  $today = date('Y-m-d');
  $t = idx_table('Teachers');
  $courses = idx_table('Courses'); $groups = idx_table('Groups');
  $out = [];
  foreach (ot_subs_with_reports(readTable('OtSubs')) as $r) {
    if ($r['type'] !== 'makeup' || (string)$r['report_done'] === 'true' || in_array($r['status'], ['cancelled', 'deleted'], true)) continue;
    if ($me['role'] === 'dept' && !(isset($t[$r['original_teacher_id']]) && (string)$t[$r['original_teacher_id']]['department_id'] === (string)$me['department_id'])) continue;
    if ($me['role'] === 'teacher' && (string)$r['original_teacher_id'] !== (string)$me['teacher_id']) continue;
    $out[] = ['id' => $r['id'], 'teacher' => $t[$r['original_teacher_id']]['name'] ?? null, 'course' => trim(($courses[$r['course_id']]['code'] ?? '') . ' ' . ($groups[$r['group_id']]['code'] ?? '')), 'round_id' => $r['round_id'], 'date' => $r['date'], 'due' => $r['report_due'], 'overdue' => $r['report_due'] !== '' ? $today > $r['report_due'] : ''];
  }
  return $out;
}

// ---------------- สรุปเสนอเบิกรายแผนก ----------------
function ot_dept_summary($roundId, $deptId): array {
  $teachers = array_filter(readTable('Teachers'), fn($t) => (string)$t['department_id'] === str($deptId) && (string)$t['ot_enabled'] === 'true');
  $claims = [];
  foreach (readTable('OtClaims') as $c) if ((string)$c['round_id'] === str($roundId) && !isset($claims[$c['teacher_id']])) $claims[$c['teacher_id']] = $c;
  $schemes = idx_table('OtSchemes');
  $rows = [];
  foreach ($teachers as $t) {
    $c = $claims[$t['id']] ?? null;
    $sm = ($c && js_true($c['summary'])) ? json_decode($c['summary'], true) : null;
    $rows[] = [
      'teacher_id' => $t['id'], 'name' => $t['name'], 'position' => $t['position'], 'scheme' => $c ? ($schemes[$c['scheme_id']]['name'] ?? null) : '',
      'status' => $c ? $c['status'] : 'none', 'vc' => $sm['byLevel']['vc'] ?? 0, 'vs' => $sm['byLevel']['vs'] ?? 0, 'bd' => $sm['byLevel']['bd'] ?? 0,
      'perHeadAmount' => $sm['perHeadAmount'] ?? 0, 'hours' => $c ? num($c['hours']) : 0, 'amount' => $c ? num($c['amount']) : 0,
      'levels' => ot_claim_levels($sm, $c ? ($schemes[$c['scheme_id']] ?? null) : null),
    ];
  }
  $total = 0; $notLocked = [];
  foreach ($rows as $r) { if ($r['status'] === 'locked') $total += $r['amount']; else $notLocked[] = $r['name']; }
  // ยอดแยกระดับ (ปวช. / ปวส. / ป.ตรี) สำหรับใบสรุปแยกตามงบที่ใช้เบิกจ่าย
  $levelTotals = [];
  foreach (OT_LEVELS as $l) {
    $amt = 0; $hrs = 0;
    foreach ($rows as $r) if ($r['status'] === 'locked') { $amt += $r['levels'][$l]['amount']; $hrs += $r['levels'][$l]['hours']; }
    $levelTotals[$l] = ['hours' => $hrs, 'amount' => round($amt, 2), 'text' => ot_baht_text(round($amt, 2))];
  }
  $subm = null;
  foreach (readTable('OtSubmissions') as $s) {
    if ((string)$s['round_id'] === str($roundId) && (string)$s['department_id'] === str($deptId) && $s['status'] === 'submitted') { $subm = $s; break; }
  }
  return ['rows' => $rows, 'total' => $total, 'totalText' => ot_baht_text($total), 'notLocked' => $notLocked, 'submission' => $subm, 'levelTotals' => $levelTotals];
}

/**
 * ยอดแยกระดับของใบเบิก 1 ใบ จากสรุปที่บันทึกตอนล็อก
 *  {vc|vs|bd: {hours: ชม.รวม(รวมรายหัว), paid: ชม.ค่าสอน, rate: บาท/ชม., perhead: บาทรายหัว, amount: บาทรวม}}
 *  ใบที่บันทึกก่อนมียอดรายสัปดาห์แยกระดับ: คิดจากชั่วโมง × อัตราของแบบการเบิก และนับรายหัวไว้ที่ระดับที่มีชั่วโมงมากที่สุด
 */
function ot_claim_levels(?array $sm, ?array $schemeRow): array {
  $sch = $schemeRow ? ot_scheme($schemeRow) : null;
  $out = [];
  foreach (OT_LEVELS as $l) $out[$l] = ['hours' => 0, 'paid' => 0, 'rate' => $sch ? num($sch['levels'][$l]['rate'] ?? 0) : 0, 'perhead' => 0, 'amount' => 0];
  if (!$sm) return $out;
  $weeks = (array)($sm['weeks'] ?? []);
  $hasLevels = false;
  foreach ($weeks as $w) if (isset($w['levels'])) { $hasLevels = true; break; }
  if ($hasLevels) {
    foreach ($weeks as $w) foreach (OT_LEVELS as $l) {
      $lv = $w['levels'][$l] ?? null;
      if (!$lv) continue;
      $paid = num($w['paid'][$l] ?? 0);
      $out[$l]['hours'] += num($lv['hours']); $out[$l]['paid'] += $paid; $out[$l]['amount'] += num($lv['amount']);
      $out[$l]['perhead'] += num($lv['amount']) - $paid * $out[$l]['rate'];
    }
  } else {
    foreach (OT_LEVELS as $l) { $out[$l]['paid'] = num($sm['byLevel'][$l] ?? 0); $out[$l]['hours'] = $out[$l]['paid']; $out[$l]['amount'] = $out[$l]['paid'] * $out[$l]['rate']; }
    $ph = num($sm['perHeadAmount'] ?? 0);
    if ($ph) { $top = OT_LEVELS[0]; foreach (OT_LEVELS as $l) if ($out[$l]['paid'] > $out[$top]['paid']) $top = $l; $out[$top]['perhead'] += $ph; $out[$top]['amount'] += $ph; }
  }
  foreach (OT_LEVELS as $l) foreach (['perhead', 'amount'] as $k) $out[$l][$k] = round($out[$l][$k], 2);
  return $out;
}

function api_otDeptSummary($token = '', $roundId = '', $deptId = '') {
  $me = auth_user($token, 'dept');
  if ($me['role'] === 'dept' && str($deptId) !== (string)$me['department_id']) throw new Exception('ดูสรุปได้เฉพาะแผนกตัวเอง');
  if (str($deptId) === '__all') {
    $departments = idx_table('Departments');
    foreach (readTable('Teachers') as $t) {
      $id = (string)$t['department_id'];
      if ((string)$t['ot_enabled'] === 'true' && !isset($departments[$id])) $departments[$id] = ['id' => $id, 'name' => 'ไม่ระบุแผนก'];
    }
    $rows = []; $totals = []; $notLocked = []; $total = 0;
    foreach ($departments as $dept) {
      $summary = ot_dept_summary($roundId, $dept['id']);
      $hours = 0; $locked = 0;
      foreach ($summary['rows'] as $row) {
        $rows[] = $row + ['department_id' => $dept['id'], 'department_name' => $dept['name']];
        if ($row['status'] === 'locked') { $hours += $row['hours']; $locked++; }
      }
      foreach ($summary['notLocked'] as $name) $notLocked[] = $name . ' (' . $dept['name'] . ')';
      $total += $summary['total'];
      $totals[] = ['department_id' => $dept['id'], 'department_name' => $dept['name'], 'hours' => $hours, 'amount' => $summary['total'], 'locked_count' => $locked, 'not_locked_count' => count($summary['notLocked']), 'levels' => $summary['levelTotals']];
    }
    $levelTotals = [];
    foreach (OT_LEVELS as $l) {
      $amt = round(array_sum(array_map(fn($d) => $d['levels'][$l]['amount'], $totals)), 2);
      $levelTotals[$l] = ['hours' => array_sum(array_map(fn($d) => $d['levels'][$l]['hours'], $totals)), 'amount' => $amt, 'text' => ot_baht_text($amt)];
    }
    return ['rows' => $rows, 'total' => $total, 'totalText' => ot_baht_text($total), 'notLocked' => $notLocked, 'submission' => null, 'departments' => $totals, 'levelTotals' => $levelTotals];
  }
  return ot_dept_summary($roundId, $deptId);
}

function api_otSubmit($token = '', $roundId = '', $deptId = '', $note = '', $cancel = false) {
  $me = auth_user($token, 'curriculum');
  if (str($deptId) === '__all' || !isset(idx_table('Departments')[str($deptId)])) throw new Exception('กรุณาเลือกแผนกวิชาเพื่อบันทึกเสนอเบิก');
  return with_lock(function () use ($me, $roundId, $deptId, $note, $cancel) {
    $rows = readTable('OtSubmissions');
    $i = null;
    foreach ($rows as $k => $s) if ((string)$s['round_id'] === str($roundId) && (string)$s['department_id'] === str($deptId) && $s['status'] === 'submitted') { $i = $k; break; }
    if (js_true($cancel)) {
      if ($i !== null) $rows[$i]['status'] = 'cancelled';
      writeTable('OtSubmissions', $rows);
      log_action($me, 'ยกเลิกเสนอเบิก', $deptId);
      return true;
    }
    if ($i !== null) throw new Exception('แผนกนี้เสนอเบิกรอบนี้แล้ว');
    $sum = ot_dept_summary($roundId, $deptId);
    $rows[] = ['id' => new_id(), 'round_id' => $roundId, 'department_id' => $deptId, 'status' => 'submitted', 'note' => js_true($note) ? $note : '', 'snapshot' => json_encode($sum, JSON_UNESCAPED_UNICODE), 'created_by' => $me['name'], 'created_at' => now_dt()];
    writeTable('OtSubmissions', $rows);
    log_action($me, 'บันทึกเสนอเบิก', str($deptId) . ' ' . $sum['total'] . ' บาท');
    return true;
  });
}

/** แนะนำแบบการเบิกตามตำแหน่ง/หน้าที่/ระดับที่สอน (ผู้ดูแลตรวจก่อนบันทึก) */
function api_otSuggestSchemes($token = '', $semesterId = '', $apply = false) {
  $me = auth_user($token, 'curriculum');
  $schemes = readTable('OtSchemes');
  $sessions = sem_sessions($semesterId);
  $groups = idx_table('Groups');
  $teachers = readTable('Teachers');
  $settings = readSettings();
  $out = [];
  foreach ($teachers as $t) {
    $lv = [];
    foreach ($sessions as $s) if (in_array((string)$t['id'], sched_ids($s['teacher_ids']), true)) $lv[ot_level_of($groups[$s['group_id']] ?? null)] = 1;
    if (!$lv) { $out[] = ['teacher_id' => $t['id'], 'name' => $t['name'], 'levels' => [], 'group' => '', 'scheme_ids' => [], 'names' => []]; continue; }
    $both = !empty($lv['vc']) && !empty($lv['vs']);
    $only = (!empty($lv['vs']) && empty($lv['vc'])) ? 'vs' : 'vc';
    $head = (string)$t['is_unit_head'] === 'true';
    $grp = $t['employment'] === 'contract' ? ($head ? 'contract_head' : 'contract_teach') : ($head ? 'head' : 'teach');
    $cand = array_values(array_filter($schemes, fn($s) => $s['group'] === $grp));
    $pick = array_values(array_filter($cand, function ($s) use ($both, $only) {
      $vc = (string)$s['vc_enabled'] === 'true'; $vs = (string)$s['vs_enabled'] === 'true';
      return $both ? ($vc && $vs) : ($only === 'vc' ? ($vc && !$vs) : ($vs && !$vc));
    }));
    if (!$pick) $pick = array_values(array_filter($cand, fn($s) => (string)$s['vc_enabled'] === 'true' && (string)$s['vs_enabled'] === 'true'));
    if ($t['employment'] === 'contract' && count($pick) > 1) {
      $t2 = $t; $t2['award_bonus'] = false;
      $capC = ot_personal_cap($t2, $settings)['cap'];
      $byCap = array_values(array_filter($pick, fn($s) => num($s['total_cap']) === $capC));
      if ($byCap) $pick = $byCap;
      else { stable_usort($pick, fn($a, $b) => num($a['total_cap']) <=> num($b['total_cap'])); $pick = array_slice($pick, 0, 1); }
    }
    $out[] = ['teacher_id' => $t['id'], 'name' => $t['name'], 'levels' => array_keys($lv), 'group' => $grp, 'scheme_ids' => array_column($pick, 'id'), 'names' => array_column($pick, 'name')];
  }
  if (js_true($apply)) with_lock(function () use ($me, $out) {
    $map = [];
    foreach ($out as $o) $map[$o['teacher_id']] = $o;
    $rows = readTable('Teachers');
    foreach ($rows as $k => $t) {
      $o = $map[$t['id']] ?? null;
      if ($o && $o['scheme_ids'] && $t['ot_scheme_ids'] === '') { $rows[$k]['ot_scheme_ids'] = implode(',', $o['scheme_ids']); $rows[$k]['ot_enabled'] = true; }
    }
    writeTable('Teachers', $rows);
    log_action($me, 'กำหนดแบบการเบิกตามคำแนะนำ', count($out) . ' คน');
  });
  return $out;
}
