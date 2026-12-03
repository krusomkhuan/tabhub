<?php
/**
 * แบบประเมินความพึงพอใจต่อระบบ TabHub
 * - ผู้ตอบเปิดฟอร์มที่ ?page=survey ได้โดยไม่ต้องเข้าระบบ (ไม่เก็บชื่อ จึงเป็นแบบไม่ระบุตัวตน)
 * - ผลเก็บแยกตามภาคเรียนที่เป็นค่าเริ่มต้นตอนตอบ
 * - ผู้ดูแลระบบเปิด/ปิดแบบประเมินและแก้คำถามได้ ผู้ที่มีเมนู survey ดูผลและส่งออก Excel ได้
 * คำถามเก็บใน Settings.survey_questions เป็น JSON [{id, sec, text}] รหัสคำถามได้จากหมวด+ข้อความ
 * แก้ข้อความคำถามแล้วจะเป็นคำถามใหม่ คะแนนของข้อเดิมไม่ถูกนำมานับปนกัน
 */

const SURVEY_GROUPS = ['student' => 'นักเรียน นักศึกษา', 'teacher' => 'ครู', 'executive' => 'ผู้บริหาร'];
const SURVEY_DEFAULT = [
  'ด้านการใช้งานระบบ' => [
    'ระบบใช้งานง่าย เมนูและขั้นตอนเข้าใจได้ทันที',
    'หน้าจออ่านง่าย สวยงาม และใช้ได้ดีทั้งบนคอมพิวเตอร์และมือถือ',
    'ระบบทำงานรวดเร็ว เปิดหน้าและบันทึกข้อมูลได้ทันใจ',
    'คู่มือและข้อความแนะนำในระบบช่วยให้ใช้งานได้ถูกต้อง',
  ],
  'ด้านข้อมูลและความถูกต้อง' => [
    'ตารางเรียน ตารางสอน และตารางใช้ห้อง ถูกต้อง ครบถ้วน และเป็นปัจจุบัน',
    'ค้นหาและดูตารางของตนเองได้สะดวก',
    'พิมพ์ ส่งออก หรือแชร์ตารางและเอกสารได้ตามต้องการ',
    'การแจ้งเตือน เช่น ตารางชนกันหรือข้อมูลไม่ครบ ช่วยลดความผิดพลาด',
  ],
  'ด้านประโยชน์ต่อการเรียนการสอนและการทำงาน' => [
    'ช่วยลดเวลาและขั้นตอนการทำงาน เช่น จัดตาราง รายงานการสอน สอนแทน/สอนชดเชย ค่าสอนเกิน',
    'ช่วยลดการใช้กระดาษและการเดินส่งเอกสาร',
    'ช่วยให้ติดตามงานและตรวจสอบข้อมูลได้สะดวกขึ้น',
  ],
  'ด้านความปลอดภัยและการบริการ' => [
    'มั่นใจในความปลอดภัยของข้อมูลส่วนบุคคล',
    'ได้รับความช่วยเหลือเมื่อแจ้งปัญหาการใช้งาน',
    'ความพึงพอใจต่อระบบ TabHub โดยรวม',
  ],
];
const SURVEY_LEVELS = [5 => 'มากที่สุด', 4 => 'มาก', 3 => 'ปานกลาง', 2 => 'น้อย', 1 => 'น้อยที่สุด'];
// ตอบจาก IP เดียวกันได้ไม่เกินเท่านี้ต่อชั่วโมง (นักเรียนทั้งห้องอาจออกเน็ตผ่าน IP เดียวกันของวิทยาลัย จึงตั้งไว้สูง)
const SURVEY_IP_LIMIT = 300;

function survey_qid(string $sec, string $text): string { return 'q' . substr(md5($sec . "\n" . $text), 0, 10); }

function survey_questions(): array {
  $raw = readSettings()['survey_questions'] ?? '';
  $list = $raw !== '' ? json_decode($raw, true) : null;
  if (is_array($list) && $list) return $list;
  $out = [];
  foreach (SURVEY_DEFAULT as $sec => $items) foreach ($items as $t) $out[] = ['id' => survey_qid($sec, $t), 'sec' => $sec, 'text' => $t];
  return $out;
}

/** แปลงคำถามเป็นข้อความสำหรับแก้ไข: บรรทัดที่ขึ้นต้นด้วย # คือหมวด บรรทัดอื่นคือคำถาม */
function survey_questions_text(array $qs): string {
  $lines = []; $sec = null;
  foreach ($qs as $q) {
    if ($q['sec'] !== $sec) { if ($lines) $lines[] = ''; $lines[] = '# ' . $q['sec']; $sec = $q['sec']; }
    $lines[] = $q['text'];
  }
  return implode("\n", $lines);
}

function survey_parse_text(string $text): array {
  $sec = 'คำถาม'; $out = []; $seen = [];
  foreach (preg_split('/\r?\n/', $text) as $line) {
    $line = trim(preg_replace('/\s+/u', ' ', $line));
    if ($line === '') continue;
    if ($line[0] === '#') { $s = trim(ltrim($line, '#')); if ($s !== '') $sec = mb_substr($s, 0, 150); continue; }
    $line = mb_substr(preg_replace('/^\d+[.)]\s*/u', '', $line), 0, 300); // ตัดเลขข้อที่พิมพ์มาเอง
    $id = survey_qid($sec, $line);
    if (isset($seen[$id])) continue;
    $seen[$id] = 1;
    $out[] = ['id' => $id, 'sec' => $sec, 'text' => $line];
  }
  if (!$out) throw new Exception('กรุณาใส่คำถามอย่างน้อย 1 ข้อ');
  if (count($out) > 60) throw new Exception('ใส่คำถามได้ไม่เกิน 60 ข้อ');
  return $out;
}

function survey_is_open(): bool { return (readSettings()['survey_open'] ?? 'true') !== 'false'; }

function survey_default_sem(): array {
  $s = readSettings(); $sems = readTable('Semesters');
  $id = js_true($s['default_semester_id'] ?? '') ? (string)$s['default_semester_id'] : '';
  foreach ($sems as $x) if ($id === '' && (string)$x['is_default'] === 'true') $id = (string)$x['id'];
  if ($id === '' && $sems) $id = (string)$sems[count($sems) - 1]['id'];
  foreach ($sems as $x) if ((string)$x['id'] === $id) return ['id' => $id, 'label' => survey_sem_label($x)];
  return ['id' => '', 'label' => ''];
}
function survey_sem_label(array $x): string { return js_true($x['label'] ?? '') ? (string)$x['label'] : $x['term'] . '/' . $x['year']; }

// ======================= ผู้ตอบ (ไม่ต้องเข้าระบบ) =======================
function api_surveyForm() {
  $s = readSettings();
  return [
    'open' => survey_is_open(), 'college_name' => $s['college_name'] ?? '', 'semester' => survey_default_sem(),
    'groups' => SURVEY_GROUPS, 'levels' => SURVEY_LEVELS, 'questions' => survey_questions(),
  ];
}

function api_surveySubmit($rec = []) {
  $rec = is_array($rec) ? $rec : [];
  if (!survey_is_open()) throw new Exception('ขณะนี้ปิดรับแบบประเมินแล้ว');
  if (trim(str($rec['website'] ?? '')) !== '') return true; // ช่องดักโปรแกรมส่งอัตโนมัติ: คนจริงไม่เห็นช่องนี้
  $group = str($rec['group'] ?? '');
  if (!isset(SURVEY_GROUPS[$group])) throw new Exception('กรุณาเลือกสถานะผู้ตอบ');
  $given = is_array($rec['scores'] ?? null) ? $rec['scores'] : [];
  $scores = []; $missing = 0;
  foreach (survey_questions() as $q) {
    $v = $given[$q['id']] ?? null;
    if (!is_numeric($v) || (int)$v < 0 || (int)$v > 5) { $missing++; continue; }
    $scores[$q['id']] = (int)$v; // 0 = ไม่ได้ใช้ / ไม่เกี่ยวข้อง ไม่นำมาคิดค่าเฉลี่ย
  }
  if ($missing) throw new Exception('ยังไม่ได้ตอบอีก ' . $missing . ' ข้อ');
  if (!array_filter($scores)) throw new Exception('กรุณาให้คะแนนอย่างน้อย 1 ข้อ');
  $key = 'survey:ip:' . sha1(client_ip() . '|' . date('YmdH'));
  $n = (int)(kvGet($key) ?? 0);
  if ($n >= SURVEY_IP_LIMIT) throw new Exception('มีการส่งแบบประเมินจากเครือข่ายนี้มากเกินไป กรุณาลองใหม่ภายหลัง');
  kvPut($key, (string)($n + 1), 3700);
  return with_lock(function () use ($group, $scores, $rec) {
    appendRows('SurveyResponses', [[
      'id' => new_id(), 'semester_id' => survey_default_sem()['id'], 'respondent' => $group, 'scores' => json_encode($scores),
      'comment' => clean_text($rec['comment'] ?? '', 1000), 'created_at' => now_dt(),
    ]]);
    return true;
  });
}

// ======================= ผลประเมิน =======================
function survey_level_text(float $m): string {
  if ($m >= 4.5) return 'มากที่สุด';
  if ($m >= 3.5) return 'มาก';
  if ($m >= 2.5) return 'ปานกลาง';
  if ($m >= 1.5) return 'น้อย';
  return 'น้อยที่สุด';
}

/** ค่าเฉลี่ยและส่วนเบี่ยงเบนมาตรฐาน (ตัวอย่าง n-1) ของคะแนน 1–5 */
function survey_stat(array $vals): array {
  $n = count($vals);
  if (!$n) return ['n' => 0, 'mean' => null, 'sd' => null, 'level' => ''];
  $m = array_sum($vals) / $n; $ss = 0;
  foreach ($vals as $v) $ss += ($v - $m) ** 2;
  return ['n' => $n, 'mean' => round($m, 2), 'sd' => $n > 1 ? round(sqrt($ss / ($n - 1)), 2) : 0, 'level' => survey_level_text($m)];
}

function survey_results(string $semId): array {
  $qs = survey_questions();
  $rows = array_values(array_filter(readTable('SurveyResponses'), fn($r) => (string)$r['semester_id'] === $semId));
  $pool = []; // [กลุ่ม|all][qid|sec:หมวด|all] => คะแนน
  $count = ['all' => 0]; $comments = [];
  foreach (SURVEY_GROUPS as $g => $_) $count[$g] = 0;
  $secOf = array_column($qs, 'sec', 'id');
  foreach ($rows as $r) {
    $g = isset(SURVEY_GROUPS[$r['respondent']]) ? $r['respondent'] : null;
    if (!$g) continue;
    $count[$g]++; $count['all']++;
    $sc = json_decode((string)$r['scores'], true) ?: [];
    foreach ($sc as $qid => $v) {
      if (!isset($secOf[$qid]) || $v < 1 || $v > 5) continue;
      foreach ([$g, 'all'] as $k) { $pool[$k][$qid][] = $v; $pool[$k]['sec:' . $secOf[$qid]][] = $v; $pool[$k]['all'][] = $v; }
    }
    if (trim((string)$r['comment']) !== '') $comments[] = ['group' => $g, 'text' => $r['comment'], 'at' => $r['created_at']];
  }
  $out = [];
  foreach (array_merge(['all'], array_keys(SURVEY_GROUPS)) as $g) {
    $items = []; $secs = [];
    foreach ($qs as $q) $items[$q['id']] = survey_stat($pool[$g][$q['id']] ?? []);
    foreach (array_unique(array_column($qs, 'sec')) as $sec) $secs[$sec] = survey_stat($pool[$g]['sec:' . $sec] ?? []);
    $out[$g] = ['label' => SURVEY_GROUPS[$g] ?? 'รวมทุกกลุ่ม', 'responses' => $count[$g], 'overall' => survey_stat($pool[$g]['all'] ?? []), 'sections' => $secs, 'items' => $items];
  }
  stable_usort($comments, fn($a, $b) => strcmp($b['at'], $a['at']));
  return ['questions' => $qs, 'groups' => $out, 'comments' => $comments];
}

function api_surveyResults($token = '', $semesterId = '') {
  $me = auth_user($token, 'curriculum');
  $sems = readTable('Semesters');
  $def = survey_default_sem();
  $semId = js_true($semesterId) ? str($semesterId) : $def['id'];
  $have = [];
  foreach (readTable('SurveyResponses') as $r) $have[(string)$r['semester_id']] = ($have[(string)$r['semester_id']] ?? 0) + 1;
  $semList = [];
  foreach ($sems as $x) $semList[] = ['id' => (string)$x['id'], 'label' => survey_sem_label($x), 'responses' => $have[(string)$x['id']] ?? 0];
  return survey_results($semId) + [
    'semester_id' => $semId, 'semesters' => $semList, 'current_semester' => $def, 'open' => survey_is_open(),
    'can_edit' => $me['base_role'] === 'admin', 'questions_text' => survey_questions_text(survey_questions()),
    'url' => rtrim(preg_replace('/[?#].*$/', '', (string)($GLOBALS['REQ_URL'] ?? '')), '/') . '/?page=survey',
  ];
}

/** ผู้ดูแลระบบ: เปิด/ปิดแบบประเมิน และแก้คำถาม (ส่ง $questionsText เป็น null เพื่อไม่แก้คำถาม) */
function api_surveyConfig($token = '', $open = true, $questionsText = null) {
  $me = auth_user($token, 'admin');
  return with_lock(function () use ($me, $open, $questionsText) {
    saveSetting('survey_open', $open === true || $open === 'true' ? 'true' : 'false');
    if (is_string($questionsText)) {
      $qs = trim($questionsText) === '' ? null : survey_parse_text($questionsText);
      saveSetting('survey_questions', $qs ? json_encode($qs, JSON_UNESCAPED_UNICODE) : ''); // ว่าง = กลับไปใช้คำถามตั้งต้น
    }
    log_action($me, 'ตั้งค่าแบบประเมินความพึงพอใจ', ($open === true || $open === 'true' ? 'เปิด' : 'ปิด') . (is_string($questionsText) ? ' / แก้คำถาม' : ''));
    return true;
  });
}

/** ผู้ดูแลระบบ: ลบคำตอบทั้งหมดของภาคเรียนที่เลือก (ย้อนกลับไม่ได้ ยกเว้นกู้จากไฟล์สำรอง) */
function api_surveyClear($token = '', $semesterId = '') {
  $me = auth_user($token, 'admin');
  $semId = str($semesterId);
  if ($semId === '') throw new Exception('กรุณาเลือกรอบการประเมิน');
  return with_lock(function () use ($me, $semId) {
    $rows = readTable('SurveyResponses');
    $keep = array_values(array_filter($rows, fn($r) => (string)$r['semester_id'] !== $semId));
    $n = count($rows) - count($keep);
    if ($n) writeTable('SurveyResponses', $keep);
    log_action($me, 'ล้างผลประเมินความพึงพอใจ', 'ภาคเรียน ' . $semId . ' จำนวน ' . $n . ' คน');
    return $n;
  });
}

function api_surveyExport($token = '', $semesterId = '') {
  auth_user($token, 'curriculum');
  $semId = js_true($semesterId) ? str($semesterId) : survey_default_sem()['id'];
  $label = $semId;
  foreach (readTable('Semesters') as $x) if ((string)$x['id'] === $semId) $label = survey_sem_label($x);
  $r = survey_results($semId);
  $gs = array_merge(['all'], array_keys(SURVEY_GROUPS));
  $head = ['ข้อ', 'หมวด / คำถาม'];
  foreach ($gs as $g) array_push($head, $r['groups'][$g]['label'] . ' x̄', 'S.D.', 'ระดับ');
  $line = function (string $no, string $text, callable $pick) use ($gs, $r) {
    $row = [$no, $text];
    foreach ($gs as $g) { $st = $pick($r['groups'][$g]); array_push($row, $st['mean'] ?? '', $st['sd'] ?? '', $st['level']); }
    return $row;
  };
  $rows = [['ผลประเมินความพึงพอใจต่อระบบ TabHub ภาคเรียนที่ ' . $label], [], $head];
  $cnt = ['', 'จำนวนผู้ตอบ (คน)'];
  foreach ($gs as $g) array_push($cnt, $r['groups'][$g]['responses'], '', '');
  $rows[] = $cnt;
  $sec = null; $no = 0;
  foreach ($r['questions'] as $q) {
    if ($q['sec'] !== $sec) { $sec = $q['sec']; $rows[] = $line('', $sec, fn($G) => $G['sections'][$sec]); }
    $rows[] = $line((string)++$no, $q['text'], fn($G) => $G['items'][$q['id']]);
  }
  $rows[] = $line('', 'รวมทุกข้อ', fn($G) => $G['overall']);
  $rows[] = [];
  $rows[] = ['', 'เกณฑ์: 4.50–5.00 มากที่สุด, 3.50–4.49 มาก, 2.50–3.49 ปานกลาง, 1.50–2.49 น้อย, 1.00–1.49 น้อยที่สุด (ไม่นับข้อที่ตอบว่าไม่ได้ใช้)'];
  if ($r['comments']) {
    $rows[] = [];
    $rows[] = ['', 'ข้อเสนอแนะ'];
    foreach ($r['comments'] as $c) $rows[] = [SURVEY_GROUPS[$c['group']], $c['text']];
  }
  return save_download(write_xlsx($rows, 'ผลประเมิน'), 'ผลประเมินความพึงพอใจ TabHub ' . preg_replace('/[\\\\\/:*?"<>|]/', '-', $label) . '.xlsx');
}
