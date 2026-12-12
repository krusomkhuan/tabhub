<?php
/** API ผู้ใช้ สิทธิ์ และข้อมูลพื้นฐาน */

// ======================= รหัสผ่าน =======================
/** รหัสแบบเดิมจากรุ่น Google Sheets คือ SHA-256 ของ salt|รหัส ระบบเปลี่ยนเป็นแบบใหม่ให้ตอนล็อกอินสำเร็จ */
function hash_password(string $pw): string { return password_hash($pw, PASSWORD_DEFAULT); }

function verify_password(string $pw, $salt, $stored): array {
  static $dummy = null;
  $stored = (string)$stored;
  if (preg_match('/^[0-9a-f]{64}$/', $stored)) {
    $dummy ??= password_hash('timing-pad', PASSWORD_DEFAULT);
    password_verify($pw, $dummy); // ใช้เวลาเท่ากัน เดาไม่ได้ว่ามีผู้ใช้นี้จริงหรือไม่
    $ok = hash_equals($stored, hash('sha256', (string)$salt . '|' . $pw));
    return ['ok' => $ok, 'legacy' => $ok];
  }
  if ($stored === '' || !str_starts_with($stored, '$')) {
    $dummy ??= password_hash('timing-pad', PASSWORD_DEFAULT);
    password_verify($pw, $dummy);
    return ['ok' => false, 'legacy' => false];
  }
  return ['ok' => password_verify($pw, $stored), 'legacy' => false];
}

function pw_text($pw): string { return ($pw === null || is_array($pw)) ? '' : (is_bool($pw) ? ($pw ? 'true' : 'false') : (string)$pw); }

require_once __DIR__ . '/permissions.php';

// ======================= ผู้ใช้และสิทธิ์ =======================
const USER_ROLES = ['teacher' => 1, 'dept' => 2, 'dept_head' => 2, 'curriculum' => 3, 'executive' => 3, 'admin' => 4];
/** หัวหน้าแผนกวิชา (dept_head) มีสิทธิ์เท่าวิชาการแผนก ระบบใช้บทบาท dept ในการทำงานทุกจุด ต่างกันที่ชื่อบทบาท */

/** ผู้บริหาร (ผู้อำนวยการ รองผู้อำนวยการ): ดูข้อมูลได้ทุกแผนกเหมือนงานพัฒนาหลักสูตรฯ แต่แก้ไขไม่ได้
 *  คำสั่งที่เปลี่ยนข้อมูลของระบบถูกกันไว้ทั้งหมด ยกเว้นเรื่องของตัวเอง (รหัสผ่าน โปรไฟล์ ลายเซ็น แจ้งปัญหา) */
const EXEC_BLOCKED_APIS = [
  'saveRow', 'deleteRow', 'bulkImport', 'copyPlans', 'placeSession', 'removeSession', 'toggleLock', 'runAutoSchedule', 'clearSchedule',
  'otSaveClaim', 'otUnlockClaim', 'otBulkLock', 'otSaveSub', 'otSubReport', 'otCancelSub', 'subDocSave', 'subDocDelete', 'otSubmit', 'otCoverConfirm', 'importFromTAB',
  'teachReportImageAdd', 'teachReportImageDelete', 'teachReportSave', 'teachReportReview', 'teachReportDelete',
  'visitSave', 'visitDelete', 'visitImageAdd', 'visitImageDelete', 'visitDocSave', 'visitDocDelete',
  'windowCreateMissing', 'windowMove', 'windowSave', 'windowOpenNow', 'windowDelete',
  'teachDocSave', 'teachDocReset', 'docFileSave', 'docFileDelete', 'planHourType', 'planHourAllocation', 'userPermSave', 'surveyConfig', 'surveyClear',
];
/** เมนูที่มีไว้แก้ข้อมูลอย่างเดียว ผู้บริหารไม่ต้องเห็น */
const EXEC_HIDDEN_MENUS = ['import', 'windows', 'user-perms'];

function is_academic_manager(array $me): bool { return in_array($me['role'] ?? '', ['admin', 'curriculum'], true); }

function session_user(array $u): array {
  return array_intersect_key($u, array_flip(['id', 'username', 'name', 'role', 'department_id', 'teacher_id']));
}

function assert_active_admin(array $users): void {
  foreach ($users as $u) if (($u['role'] ?? '') === 'admin' && (string)($u['active'] ?? '') !== 'false' && ($u['active'] ?? true) !== false) return;
  throw new Exception('ต้องมีบัญชีผู้ดูแลระบบที่เปิดใช้งานอย่างน้อย 1 บัญชี');
}

function auth_user($token, ?string $need = null): array {
  $raw = (is_string($token) && $token !== '') ? kvGet('cache:tok_' . $token) : null;
  if (!$raw) throw new Exception('SESSION_EXPIRED');
  $u = json_decode($raw, true);
  $users = readTable('users');
  $i = find_row($users, str($u['id'] ?? ''));
  if ($i === null || (string)($users[$i]['active'] ?? '') === 'false' || ($users[$i]['active'] ?? true) === false) {
    kvDel('cache:tok_' . $token); throw new Exception('SESSION_EXPIRED');
  }
  $u = session_user($users[$i]); // สิทธิ์และแผนกปัจจุบัน ไม่ใช้สิทธิ์เก่าจาก token
  if (!isset(USER_ROLES[$u['role'] ?? ''])) throw new Exception('ไม่มีสิทธิ์ทำรายการนี้');
  kvPut('cache:tok_' . $token, json_encode($u, JSON_UNESCAPED_UNICODE), 21600);
  presence_touch($u);
  // หัวหน้าแผนกวิชาหลายแผนก: สลับแผนกที่ทำงานอยู่ได้ (เลือกไว้ต่อ token)
  $opts = user_dept_options($u);
  if (count($opts) > 1) {
    $u['dept_options'] = $opts;
    $act = (string)(kvGet('cache:actdept_' . $token) ?? '');
    if ($act !== '' && in_array($act, $opts, true)) $u['department_id'] = $act;
  }
  $menus = perm_effective($users[$i]);
  $base = $u['role'];
  if ($base === 'dept_head') $u['role'] = 'dept';
  if ($base === 'executive') {
    if (in_array($GLOBALS['REQ_FN'] ?? '', EXEC_BLOCKED_APIS, true)) throw new Exception('บัญชีผู้บริหารดูข้อมูลได้อย่างเดียว แก้ไขไม่ได้');
    $u['role'] = 'curriculum'; // ขอบเขตการดูเท่างานพัฒนาหลักสูตรฯ คือทุกแผนก
  }
  $u = perm_apply_request($u, $menus);
  if ($need && USER_ROLES[$u['role']] < (USER_ROLES[$need] ?? 99)) throw new Exception('ไม่มีสิทธิ์ทำรายการนี้');
  return normalize_row_names('users', $u) + ['base_role' => $base, 'menus' => $menus];
}

function api_login($username = '', $password = '') {
  $username = strtolower(trim(str($username ?? '')));
  $users = readTable('users');
  $idx = null;
  foreach ($users as $i => $x) {
    if (strtolower((string)$x['username']) === $username && (string)$x['active'] !== 'false') { $idx = $i; break; }
  }
  $u = $idx !== null ? $users[$idx] : null;
  $r = verify_password(pw_text($password), $u['salt'] ?? '', $u['pass_hash'] ?? '');
  if (!$u || !$r['ok']) throw new Exception('ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง');
  if ($r['legacy']) { // เปลี่ยนรหัสแบบเดิมเป็นแบบใหม่
    $users[$idx]['salt'] = uuid();
    $users[$idx]['pass_hash'] = hash_password(pw_text($password));
    writeTable('users', $users);
  }
  return login_session($u, 'login');
}

function login_session(array $u, string $how): array {
  $token = uuid();
  if (!isset(USER_ROLES[$u['role'] ?? ''])) throw new Exception('บัญชีนี้ยังไม่ได้กำหนดสิทธิ์ที่ถูกต้อง กรุณาติดต่อผู้ดูแลระบบ');
  $info = session_user($u);
  kvPut('cache:tok_' . $token, json_encode($info, JSON_UNESCAPED_UNICODE), 21600);
  log_action($info, $how, '');
  return ['token' => $token, 'user' => $info];
}

// ======================= เข้าสู่ระบบด้วย Google =======================
/** ตรวจ ID token จาก Google Identity Services กับ Google โดยตรง แล้วเข้าบัญชีที่อีเมลตรงกัน
 *  ไม่สร้างบัญชีใหม่ ผู้ใช้ต้องมีบัญชีและกรอกอีเมลนี้ไว้ในโปรไฟล์ (หรือผู้ดูแลกรอกให้) ก่อน */
function api_googleLogin($credential = '') {
  $st = readSettings();
  $clientId = trim((string)($st['google_client_id'] ?? ''));
  if ($clientId === '') throw new Exception('ยังไม่ได้เปิดใช้การเข้าสู่ระบบด้วย Google');
  $credential = str($credential);
  if ($credential === '' || strlen($credential) > 4096 || !preg_match('/^[\w-]+\.[\w-]+\.[\w-]+$/', $credential)) throw new Exception('ข้อมูลจาก Google ไม่ถูกต้อง');
  $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 15, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: tabhub\r\n"]]);
  $body = @file_get_contents('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential), false, $ctx);
  $code = preg_match('/\s(\d{3})\s?/', $http_response_header[0] ?? '', $m) ? (int)$m[1] : 0;
  if ($body === false || $code === 0) throw new Exception('เชื่อมต่อ Google ไม่ได้ กรุณาลองใหม่');
  $t = json_decode((string)$body, true);
  if ($code !== 200 || !is_array($t)) throw new Exception('การยืนยันตัวตนกับ Google ไม่สำเร็จ กรุณาลองใหม่');
  if (($t['aud'] ?? '') !== $clientId || !in_array($t['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true) || (int)($t['exp'] ?? 0) < time()) throw new Exception('การยืนยันตัวตนกับ Google ไม่สำเร็จ กรุณาลองใหม่');
  $email = strtolower(trim((string)($t['email'] ?? '')));
  if ($email === '' || !in_array($t['email_verified'] ?? '', [true, 'true'], true)) throw new Exception('บัญชี Google นี้ยังไม่ได้ยืนยันอีเมล');
  // เว้นว่าง = รับทุกอีเมล (ในและนอกองค์กร) หรือระบุหลายโดเมนคั่นด้วย , เช่น pticec.ac.th, gmail.com
  $domains = array_values(array_filter(array_map(fn($d) => strtolower(trim($d, " @\t")), preg_split('/[,\s]+/', (string)($st['google_domain'] ?? '')))));
  if ($domains && !in_array(substr(strrchr($email, '@'), 1), $domains, true)) throw new Exception('ใช้ได้เฉพาะอีเมล @' . implode(', @', $domains));
  $found = [];
  foreach (readTable('users') as $x) {
    if (strtolower(trim((string)($x['email'] ?? ''))) === $email && (string)($x['active'] ?? '') !== 'false' && ($x['active'] ?? true) !== false) $found[] = $x;
  }
  if (!$found) throw new Exception('ไม่พบบัญชีที่ใช้อีเมล ' . $email . ' — เข้าระบบด้วยชื่อผู้ใช้แล้วเพิ่มอีเมลนี้ในโปรไฟล์ หรือติดต่อผู้ดูแลระบบ');
  if (count($found) > 1) throw new Exception('อีเมล ' . $email . ' ผูกกับหลายบัญชี กรุณาติดต่อผู้ดูแลระบบ');
  return login_session($found[0], 'googleLogin');
}

/** อีเมลใช้เข้าสู่ระบบด้วย Google จึงห้ามซ้ำกับบัญชีอื่น */
function assert_email_unique(array $users, string $email, string $selfId): void {
  $e = strtolower(trim($email));
  if ($e === '') return;
  foreach ($users as $x) if ((string)$x['id'] !== $selfId && strtolower(trim((string)($x['email'] ?? ''))) === $e) throw new Exception('อีเมลนี้ถูกใช้กับบัญชีอื่นแล้ว');
}

function api_logout($token = '') {
  if (is_string($token) && $token !== '') {
    $u = json_decode((string)(kvGet('cache:tok_' . $token) ?? ''), true);
    if (is_array($u) && isset($u['id'])) kvDel('cache:online_' . $u['id']);
    kvDel('cache:tok_' . $token); kvDel('cache:actdept_' . $token);
  }
  return true;
}

// ======================= ผู้ใช้ที่ออนไลน์ =======================
/** ถือว่าออนไลน์ถ้ามีคำขอเข้ามาภายใน ONLINE_TTL วินาที หน้าเว็บส่งสัญญาณทุก 60 วินาทีขณะเปิดอยู่ */
const ONLINE_TTL = 150;
function presence_touch(array $u): void {
  kvPut('cache:online_' . $u['id'], json_encode(['name' => $u['name'] ?? '', 'role' => $u['role'] ?? '', 't' => time()], JSON_UNESCAPED_UNICODE), ONLINE_TTL);
}
/** จำนวนผู้ใช้ที่ออนไลน์ รายชื่อเห็นเฉพาะผู้ดูแลระบบ งานพัฒนาหลักสูตรฯ และผู้บริหาร */
function api_onlineUsers($token = '') {
  $me = auth_user($token);
  $st = db()->prepare("SELECT k, v FROM `_kv` WHERE k LIKE 'cache:online\_%' AND exp >= ?");
  $st->execute([ms_now()]);
  $list = [];
  foreach ($st->fetchAll() as $r) {
    $x = json_decode((string)$r['v'], true);
    if (!is_array($x)) continue;
    $list[] = ['id' => substr($r['k'], 13), 'name' => (string)($x['name'] ?? ''), 'role' => (string)($x['role'] ?? ''), 't' => (int)($x['t'] ?? 0)];
  }
  usort($list, fn($a, $b) => $b['t'] <=> $a['t']);
  $seeNames = in_array($me['base_role'], ['admin', 'curriculum', 'executive'], true);
  return ['count' => count($list), 'users' => $seeNames ? $list : null, 'now' => time()];
}

/** แผนกที่ผู้ใช้ระดับแผนกทำงานได้: แผนกของบัญชี + แผนกที่ครูที่ผูกไว้เป็นหัวหน้าแผนกวิชาเพิ่มเติม (head_dept_ids) */
function user_dept_options(array $u): array {
  if (!in_array($u['role'] ?? '', ['dept', 'dept_head'], true) || (string)($u['department_id'] ?? '') === '') return [];
  $opts = [(string)$u['department_id']];
  $t = (string)($u['teacher_id'] ?? '') !== '' ? (idx_table('Teachers')[(string)$u['teacher_id']] ?? null) : null;
  if ($t) {
    $depts = idx_table('Departments');
    foreach (explode(',', (string)($t['head_dept_ids'] ?? '')) as $d) { $d = trim($d); if ($d !== '' && isset($depts[$d]) && !in_array($d, $opts, true)) $opts[] = $d; }
  }
  return $opts;
}

/** หัวหน้าแผนกวิชาหลายแผนกเลือกแผนกที่จะทำงาน */
function api_setActiveDept($token = '', $deptId = '') {
  $me = auth_user($token);
  $deptId = str($deptId);
  if (!in_array($deptId, $me['dept_options'] ?? [], true)) throw new Exception('ไม่มีสิทธิ์ในแผนกนี้');
  kvPut('cache:actdept_' . $token, $deptId, 21600);
  return true;
}

function api_getCollegeName() { $st = readSettings(); return ['college_name' => $st['college_name'] ?? '', 'google_client_id' => trim((string)($st['google_client_id'] ?? ''))]; }
function api_getWebAppUrl() { return $GLOBALS['REQ_URL'] ?? ''; }

function api_changePassword($token = '', $oldPw = '', $newPw = '') {
  $me = auth_user($token);
  if (mb_strlen(pw_text($newPw)) < 6) throw new Exception('รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร');
  return with_lock(function () use ($me, $oldPw, $newPw) {
    $users = readTable('users');
    $i = find_row($users, $me['id']);
    if ($i === null || !verify_password(pw_text($oldPw), $users[$i]['salt'], $users[$i]['pass_hash'])['ok']) throw new Exception('รหัสผ่านเดิมไม่ถูกต้อง');
    $users[$i]['salt'] = uuid(); $users[$i]['pass_hash'] = hash_password(pw_text($newPw));
    writeTable('users', $users);
    return true;
  });
}

/** รูปโปรไฟล์เก็บในแถวผู้ใช้ จึงต้องเล็กกว่าที่คอลัมน์ TEXT รับได้ (64 KB หลังแปลงเป็น base64) */
const AVATAR_MAX_BYTES = 45000;

function user_avatar($id): string {
  $users = readTable('users');
  $i = find_row($users, str($id));
  $v = $i === null ? '' : (string)($users[$i]['avatar'] ?? '');
  // ไฟล์สำรองที่อัปโหลดอาจมีค่าแปลกปลอม จึงส่งออกเฉพาะรูปตามรูปแบบที่ระบบสร้าง
  return preg_match('#^data:image/(jpeg|png);base64,[A-Za-z0-9+/=]+$#', $v) ? $v : '';
}

/** โปรไฟล์ของผู้ใช้เอง ชื่อผู้ใช้และสิทธิ์ให้ผู้ดูแลระบบเป็นผู้เปลี่ยน */
function api_profileGet($token = '') {
  $me = auth_user($token);
  $users = readTable('users');
  $i = find_row($users, $me['id']);
  if ($i === null) throw new Exception('ไม่พบบัญชีผู้ใช้');
  // หน้าที่พิเศษเก็บในข้อมูลครู แสดงในแบบฟอร์มตารางสอน เฉพาะบัญชีที่ผูกกับครู
  $tid = (string)($me['teacher_id'] ?? '');
  $t = $tid !== '' ? (idx_table('Teachers')[$tid] ?? null) : null;
  return ['username' => $users[$i]['username'], 'name' => $users[$i]['name'], 'email' => $users[$i]['email'], 'avatar' => user_avatar($me['id']),
    'has_teacher' => $t !== null, 'special_duty' => $t['special_duty'] ?? ''];
}

/** $avatar: null = คงรูปเดิม, '' = ลบรูป, นอกนั้นเป็น base64 ของไฟล์รูป; $specialDuty: null = ไม่แก้ */
function api_profileSave($token = '', $name = '', $email = '', $avatar = null, $specialDuty = null) {
  $me = auth_user($token);
  $name = trim(str($name)); $email = trim(str($email));
  if ($specialDuty !== null) {
    $specialDuty = trim(str($specialDuty));
    if (mb_strlen($specialDuty) > 300) throw new Exception('หน้าที่พิเศษยาวเกินไป (ไม่เกิน 300 ตัวอักษร)');
  }
  if ($name === '') throw new Exception('กรุณากรอกชื่อ-นามสกุล');
  if (mb_strlen($name) > 120) throw new Exception('ชื่อยาวเกินไป');
  if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new Exception('รูปแบบอีเมลไม่ถูกต้อง');
  $uri = null;
  if ($avatar !== null) {
    $uri = '';
    if (str($avatar) !== '') {
      $bytes = base64_decode(str($avatar), true);
      if ($bytes === false) throw new Exception('อ่านไฟล์รูปไม่สำเร็จ');
      if (strlen($bytes) > AVATAR_MAX_BYTES) throw new Exception('รูปโปรไฟล์มีขนาดใหญ่เกินไป');
      $ext = report_image_ext($bytes);
      if ($ext === '') throw new Exception('รองรับเฉพาะรูป JPG และ PNG');
      $uri = 'data:image/' . ($ext === 'jpg' ? 'jpeg' : 'png') . ';base64,' . base64_encode($bytes);
    }
  }
  return with_lock(function () use ($me, $token, $name, $email, $uri, $specialDuty) {
    $users = readTable('users');
    $i = find_row($users, $me['id']);
    if ($i === null) throw new Exception('ไม่พบบัญชีผู้ใช้');
    assert_email_unique($users, $email, (string)$me['id']);
    $users[$i]['name'] = $name; $users[$i]['email'] = $email;
    if ($uri !== null) $users[$i]['avatar'] = $uri;
    writeTable('users', $users);
    $tid = (string)($me['teacher_id'] ?? '');
    if ($specialDuty !== null && $tid !== '') {
      $teachers = readTable('Teachers');
      $k = find_row($teachers, $tid);
      if ($k !== null && (string)($teachers[$k]['special_duty'] ?? '') !== $specialDuty) {
        $teachers[$k]['special_duty'] = $specialDuty;
        writeTable('Teachers', $teachers);
      }
    }
    // ชื่อบนหน้าเว็บและในประวัติการแก้ไขอ่านจากข้อมูลการเข้าระบบ จึงต้องอัปเดตด้วย
    $me['name'] = $name;
    kvPut('cache:tok_' . $token, json_encode($me, JSON_UNESCAPED_UNICODE), 21600);
    log_action($me, 'แก้ไขโปรไฟล์', '');
    return $me + ['avatar' => user_avatar($me['id'])];
  });
}

// ======================= สิทธิ์เมนูรายบุคคล (เจ้าหน้าที่งานพัฒนาหลักสูตรฯ) =======================
/** งานหลักสูตรฯ กำหนดสิทธิ์เมนูให้ครูและวิชาการแผนกได้ ไม่เกี่ยวกับบัญชี บทบาท หรือรหัสผ่าน ซึ่งยังเป็นของผู้ดูแลระบบ */
const PERM_EDITABLE_ROLES = ['teacher', 'dept', 'dept_head'];

/** ต้องเป็นงานหลักสูตรฯ หรือผู้ดูแลระบบจริง ไม่ใช่สิทธิ์ที่ได้จากการเพิ่มเมนู เพื่อไม่ให้ส่งต่อสิทธิ์กันเองได้ */
function perm_manager(string $token): array {
  $me = auth_user($token, 'curriculum');
  if (!in_array($me['base_role'] ?? '', ['curriculum', 'admin'], true)) throw new Exception('เฉพาะเจ้าหน้าที่งานพัฒนาหลักสูตรฯ และผู้ดูแลระบบ');
  return $me;
}

function api_userPermList($token = '') {
  perm_manager($token);
  $out = [];
  foreach (readTable('users') as $u) {
    if (!in_array($u['role'], PERM_EDITABLE_ROLES, true)) continue;
    $out[] = ['id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'role' => $u['role'], 'department_id' => $u['department_id'],
      'teacher_id' => $u['teacher_id'], 'active' => $u['active'], 'menu_perms' => perm_parse($u['menu_perms'] ?? '')];
  }
  return $out;
}

/** $menus = รหัสเมนูที่ติ๊กไว้ทั้งหมด ระบบเก็บเฉพาะส่วนที่ต่างจากบทบาท */
function api_userPermSave($token = '', $id = '', $menus = []) {
  $me = perm_manager($token);
  return with_lock(function () use ($me, $id, $menus) {
    $users = readTable('users');
    $i = find_row($users, str($id));
    if ($i === null) throw new Exception('ไม่พบบัญชีผู้ใช้');
    if ((string)$users[$i]['id'] === (string)$me['id']) throw new Exception('กำหนดสิทธิ์ของตัวเองไม่ได้');
    if (!in_array($users[$i]['role'], PERM_EDITABLE_ROLES, true)) throw new Exception('กำหนดสิทธิ์ได้เฉพาะบัญชีครูผู้สอนและวิชาการแผนก');
    $users[$i]['menu_perms'] = perm_encode($users[$i]['role'], is_array($menus) ? $menus : []);
    writeTable('users', $users);
    log_action($me, 'กำหนดสิทธิ์เมนูรายบุคคล', $users[$i]['name']);
    return perm_parse($users[$i]['menu_perms']);
  });
}

function api_listUsers($token = '') {
  auth_user($token, 'admin');
  $sigs = sig_count_by_user();
  return array_map(fn($u) => [
    'signatures' => $sigs[$u['id']] ?? 0,
    'id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'role' => $u['role'], 'department_id' => $u['department_id'],
    'teacher_id' => $u['teacher_id'], 'email' => $u['email'], 'active' => $u['active'], 'has_password' => $u['pass_hash'] !== '', 'menu_perms' => perm_parse($u['menu_perms'] ?? ''),
  ], readTable('users'));
}

function api_saveUser($token = '', $data = []) {
  $me = auth_user($token, 'admin');
  $data = (array)$data;
  return with_lock(function () use ($me, $data) {
    $users = readTable('users');
    $uname = strtolower(trim(str($data['username'] ?? '')));
    if ($uname === '') throw new Exception('กรุณาระบุชื่อผู้ใช้');
    $id = $data['id'] ?? '';
    foreach ($users as $x) if (strtolower((string)$x['username']) === $uname && $x['id'] !== $id) throw new Exception('ชื่อผู้ใช้นี้มีอยู่แล้ว');
    $i = js_true($id) ? find_row($users, $id) : null;
    if ($i === null) {
      if (!js_true($data['password'] ?? '')) throw new Exception('กรุณาตั้งรหัสผ่าน');
      $users[] = ['id' => new_id()];
      $i = count($users) - 1;
    }
    $u = $users[$i];
    $u['username'] = $uname; $u['name'] = $data['name'] ?? '';
    $u['role'] = js_true($data['role'] ?? '') ? $data['role'] : 'teacher';
    $u['department_id'] = $data['department_id'] ?? ''; $u['teacher_id'] = $data['teacher_id'] ?? '';
    if (!is_string($u['role']) || !isset(USER_ROLES[$u['role']])) throw new Exception('กรุณาเลือกสิทธิ์ที่ถูกต้อง');
    if (in_array($u['role'], ['dept', 'dept_head'], true) && !isset(idx_table('Departments')[str($u['department_id'])])) throw new Exception('สิทธิ์วิชาการแผนกต้องระบุแผนกวิชา');
    if ($u['role'] === 'teacher' && !isset(idx_table('Teachers')[str($u['teacher_id'])])) throw new Exception('สิทธิ์ครูผู้สอนต้องผูกกับรายชื่อครู');
    if (js_true($u['teacher_id'])) {
      $teacher = idx_table('Teachers')[str($u['teacher_id'])] ?? null;
      if (!$teacher) throw new Exception('ไม่พบรายชื่อครูที่เลือก');
      if (in_array($u['role'], ['dept', 'dept_head'], true) && (string)$teacher['department_id'] !== str($u['department_id'])) throw new Exception('ครูที่ผูกกับวิชาการแผนกต้องอยู่ในแผนกเดียวกัน');
      if ($u['role'] === 'teacher') $u['department_id'] = $teacher['department_id'];
    }
    $u['email'] = js_true($data['email'] ?? '') ? $data['email'] : ($u['email'] ?? '');
    assert_email_unique($users, (string)$u['email'], (string)$u['id']);
    $active = $data['active'] ?? true;
    $u['active'] = !($active === false || $active === 'false');
    if (js_true($data['password'] ?? '')) {
      if (mb_strlen(pw_text($data['password'])) < 6) throw new Exception('รหัสผ่านต้องมีอย่างน้อย 6 ตัวอักษร');
      $u['salt'] = uuid(); $u['pass_hash'] = hash_password(pw_text($data['password']));
    }
    $permChange = null;
    if (array_key_exists('menus', $data)) {
      $before = (string)($u['menu_perms'] ?? '');
      $u['menu_perms'] = perm_encode($u['role'], $data['menus']);
      $p = perm_parse($u['menu_perms']);
      foreach ($p['grant'] as $m) if (MENU_ACCESS[$m][0] === 'dept' && !js_true($u['department_id'])) throw new Exception('เมนูระดับแผนกต้องระบุแผนกวิชาของผู้ใช้ก่อน');
      if ($before !== $u['menu_perms']) $permChange = $uname . ' เพิ่ม: ' . (implode(', ', $p['grant']) ?: '-') . ' ถอน: ' . (implode(', ', $p['deny']) ?: '-');
    }
    $users[$i] = $u;
    assert_active_admin($users);
    writeTable('users', $users);
    log_action($me, 'saveUser', $uname);
    if ($permChange !== null) log_action($me, 'กำหนดสิทธิ์เมนู', $permChange);
    return true;
  });
}

function api_deleteUser($token = '', $id = '') {
  $me = auth_user($token, 'admin');
  if ($id === $me['id']) throw new Exception('ลบบัญชีตัวเองไม่ได้');
  return with_lock(function () use ($me, $id) {
    $users = array_values(array_filter(readTable('users'), fn($x) => $x['id'] !== $id));
    assert_active_admin($users);
    writeTable('users', $users);
    // ลายเซ็นของบัญชีที่ลบไม่ต้องเก็บไว้
    writeTable('Signatures', array_values(array_filter(readTable('Signatures'), fn($r) => (string)$r['owner'] !== 'u:' . $id)));
    log_action($me, 'deleteUser', $id);
    return true;
  });
}

/** สร้างบัญชีครูทุกคนอัตโนมัติ (ชื่อผู้ใช้ = รหัสครูหรืออีเมล) */
function api_bulkCreateTeacherUsers($token = '', $defaultPassword = '') {
  $me = auth_user($token, 'admin');
  if (mb_strlen(pw_text($defaultPassword)) < 6) throw new Exception('รหัสผ่านเริ่มต้นต้องมีอย่างน้อย 6 ตัวอักษร');
  return with_lock(function () use ($me, $defaultPassword) {
    $users = readTable('users');
    $linked = []; $taken = [];
    foreach ($users as $u) { if ($u['teacher_id'] !== '') $linked[$u['teacher_id']] = 1; $taken[strtolower((string)$u['username'])] = 1; }
    $n = 0;
    foreach (readTable('Teachers') as $t) {
      if (isset($linked[$t['id']])) continue;
      $uname = strtolower($t['email'] !== '' ? explode('@', $t['email'])[0] : ($t['code'] !== '' ? $t['code'] : 't' . $t['id']));
      if (isset($taken[$uname])) $uname .= '_' . substr((string)$t['id'], 0, 4);
      $users[] = ['id' => new_id(), 'username' => $uname, 'name' => $t['name'], 'role' => 'teacher', 'department_id' => $t['department_id'], 'teacher_id' => $t['id'], 'salt' => uuid(), 'pass_hash' => hash_password(pw_text($defaultPassword)), 'active' => true];
      $taken[$uname] = 1; $n++;
    }
    writeTable('users', $users);
    log_action($me, 'bulkCreateTeacherUsers', $n . ' บัญชี');
    return $n;
  });
}

// ======================= สิทธิ์อ่านข้อมูล =======================
// วุฒิการศึกษาและหน้าที่พิเศษพิมพ์อยู่บนตารางสอน (หน้าเผยแพร่ก็แสดง) จึงไม่นับเป็นข้อมูลส่วนตัว
const TEACHER_PRIVATE = ['email', 'award_note'];
const TEACHER_OT_FIELDS = ['employment', 'service_start', 'award_bonus', 'ot_scheme_ids', 'ot_cap'];

/** ตัดข้อมูลส่วนตัวของครูตามสิทธิ์ผู้ดู: แถวของตัวเองเห็นครบ, แผนกเห็นข้อมูลการเบิกเฉพาะครูในแผนก */
function teachers_for(array $me, array $rows): array {
  if (is_academic_manager($me)) return $rows;
  return array_map(function ($t) use ($me) {
    if ((string)$t['id'] === (string)($me['teacher_id'] ?? '')) return $t;
    foreach (TEACHER_PRIVATE as $f) $t[$f] = '';
    if (!($me['role'] === 'dept' && (string)$t['department_id'] === (string)($me['department_id'] ?? ''))) {
      foreach (TEACHER_OT_FIELDS as $f) $t[$f] = '';
      if ($me['role'] === 'teacher') $t['ot_enabled'] = '';
    }
    return $t;
  }, $rows);
}

/** แถวที่ผู้ใช้มีสิทธิ์เห็น สำหรับตารางข้อมูลการเบิกและประวัติการแก้ไข */
function scope_rows(array $me, string $name, array $rows): array {
  if (is_academic_manager($me)) return $rows;
  if ($name === 'Log') {
    if ($me['role'] !== 'dept') throw new Exception('ไม่อนุญาต');
    return array_values(array_filter($rows, fn($r) => (string)($r['user'] ?? '') === (string)$me['name']));
  }
  if ($name === 'SupervisionVisits') {
    $units = [];
    return array_values(array_filter($rows, function ($r) use ($me, &$units) {
      $sem = (string)$r['semester_id'];
      if (!isset($units[$sem])) $units[$sem] = supervise_units($sem);
      $unit = $units[$sem][(string)$r['unit_key']] ?? null;
      return $unit && supervise_can_see($me, $unit);
    }));
  }
  if ($name === 'TeachReports') {
    $teachers = idx_table('Teachers');
    return array_values(array_filter($rows, function ($r) use ($me, $teachers) {
      if ($me['role'] === 'dept') return isset($teachers[$r['teacher_id']]) && (string)$teachers[$r['teacher_id']]['department_id'] === (string)$me['department_id'];
      return (string)$r['teacher_id'] === (string)($me['teacher_id'] ?? '');
    }));
  }
  if ($name === 'OtSubmissions') {
    if ($me['role'] !== 'dept') throw new Exception('ไม่อนุญาต');
    return array_values(array_filter($rows, fn($r) => (string)$r['department_id'] === (string)$me['department_id']));
  }
  if (!in_array($name, ['OtClaims', 'OtAbsences', 'OtSubs'], true)) return $rows;
  $teachers = idx_table('Teachers');
  $mine = function ($id) use ($me, $teachers) {
    if ($me['role'] === 'dept') return isset($teachers[$id]) && (string)$teachers[$id]['department_id'] === (string)$me['department_id'];
    return (string)$id === (string)($me['teacher_id'] ?? '');
  };
  return array_values(array_filter($rows, fn($r) => ($r['teacher_id'] ?? '') === '*' || $mine($r['teacher_id'] ?? '') || ($name === 'OtSubs' && $mine($r['original_teacher_id']))));
}

// ======================= ข้อมูลพื้นฐาน =======================
function api_bootstrap($token = '', $semesterId = '') {
  $me = auth_user($token);
  // สำรองอัตโนมัติตอนเปิดหน้าเว็บ (ทุกวันอาทิตย์) ไม่พึ่งการทำงานหลังส่งคำตอบ ซึ่งโฮสติ้งบางแห่งหยุดสคริปต์
  backup_auto_run('page_load');
  arabic_digits_once();
  award_bonus_hours_once();
  $s = readSettings();
  $sems = readTable('Semesters');
  $known = false;
  foreach ($sems as $x) if (js_true($semesterId) && (string)$x['id'] === (string)$semesterId) $known = true;
  $sem = $known ? $semesterId : (js_true($s['default_semester_id'] ?? '') ? $s['default_semester_id'] : ($sems ? $sems[count($sems) - 1]['id'] : ''));
  $data = [];
  foreach (['Semesters', 'Departments', 'Majors', 'Teachers', 'Buildings', 'Rooms', 'Courses', 'Groups', 'LockedSlots', 'PlcSlots', 'ColorGroups', 'Windows', 'OtSchemes', 'OtPerHead', 'OtRounds', 'OtBlocked'] as $t) $data[$t] = readTable($t);
  $data['Teachers'] = teachers_for(perm_data_view($me), $data['Teachers']);
  return [
    'sem' => $sem,
    'plans' => array_values(array_filter(readTable('Plans'), fn($p) => (string)$p['semester_id'] === (string)$sem)),
    'sessions' => sem_sessions($sem),
    'me' => $me + ['avatar' => user_avatar($me['id'])], 'settings' => $s, 'days' => DAY_NAMES, 'url' => $GLOBALS['REQ_URL'] ?? '',
    'backup_warning' => $me['role'] === 'admin' ? (backup_warning() ?: backup_offsite_reminder()) : '',
    'data' => $data,
  ];
}

function api_listTable($token = '', $name = '', $filter = null) {
  $me = auth_user($token);
  if (!is_string($name) || !isset(SCHEMA[$name]) || $name === 'users') throw new Exception('ไม่อนุญาต');
  $rows = scope_rows($me, $name, readTable($name));
  if (is_array($filter) && $filter) {
    $rows = array_values(array_filter($rows, function ($r) use ($filter) {
      foreach ($filter as $k => $v) if (str($r[$k] ?? 'undefined') !== str($v)) return false;
      return true;
    }));
  }
  return $name === 'Teachers' ? teachers_for(perm_data_view($me), $rows) : $rows;
}

function api_saveRow($token = '', $name = '', $row = []) {
  if (!is_string($name)) throw new Exception('แก้ไขตารางนี้ไม่ได้');
  $me = auth_user($token, EDITABLE[$name] ?? 'admin');
  if (!isset(EDITABLE[$name])) throw new Exception('แก้ไขตารางนี้ไม่ได้');
  $row = (array)$row;
  if ($name === 'Semesters' && js_true($row['start_date'] ?? '') && js_true($row['end_date'] ?? '') && str($row['end_date']) < str($row['start_date'])) throw new Exception('วันปิดภาคเรียนต้องไม่ก่อนวันเปิดภาคเรียน');
  return with_lock(function () use ($me, $name, $row) {
    $rows = readTable($name);
    $id = $row['id'] ?? '';
    $i = js_true($id) ? find_row($rows, $id) : null;
    // ตรวจสิทธิ์จากแถวเดิมด้วย ไม่ใช่แค่ค่าที่ส่งมา
    if ($name === 'Plans') assert_dept_can_save_plan($me, $i !== null ? $rows[$i] : null, $row);
    if ($i !== null && $name === 'OtAbsences') { assert_ot_teacher($me, $rows[$i]['teacher_id']); assert_claim_open($rows[$i]['round_id'], $rows[$i]['teacher_id']); }
    if ($name === 'OtAbsences') {
      assert_ot_teacher($me, $row['teacher_id'] ?? '');
      assert_claim_open($row['round_id'] ?? '', $row['teacher_id'] ?? '');
      $row['created_by'] = $me['name'];
    }
    if ($name === 'PlcSlots') {
      if ($i !== null) assert_plc_can_edit($me, $rows[$i]);
      if ($me['role'] === 'dept') $row['department_id'] = $me['department_id']; // ตัวแทนแผนกกำหนดได้เฉพาะแผนกตัวเอง
      assert_plc_can_edit($me, $row);
      if (!js_true($row['department_id'] ?? '') && !js_true($row['teacher_id'] ?? '')) throw new Exception('กรุณาเลือกแผนกหรือครู');
      if (num($row['start'] ?? 0) < 1) throw new Exception('กรุณาเลือกคาบเริ่ม');
      if ((string)($row['day'] ?? '') === '') throw new Exception('กรุณาเลือกวัน');
    }
    if ($i === null) { $rows[] = ['id' => new_id()]; $i = count($rows) - 1; }
    foreach (SCHEMA[$name] as $h) if ($h !== 'id' && array_key_exists($h, $row)) $rows[$i][$h] = $row[$h];
    $cur = $rows[$i];
    if ($name === 'Plans' && array_intersect(['split', 'periods', 'course_id'], array_keys($row))) {
      $error = sched_split_error($cur, ['courses' => idx_table('Courses')]);
      if ($error !== '') throw new Exception($error);
    }
    if ($name === 'Plans') {
      if (sched_is_workplace($cur, ['courses' => idx_table('Courses')]) && in_array($row['hour_type'] ?? '', ['out', 'none'], true)) throw new Exception('คาบสถานประกอบการต้องเป็นคาบใน และนำมาเบิกไม่ได้');
      $error = sched_allocation_error($cur, readTable('Sessions'), ['courses' => idx_table('Courses')]);
      if ($error !== '') throw new Exception($error);
    }
    if ($name === 'Semesters' && str($cur['is_default'] ?? '') === 'true') {
      foreach ($rows as $k => $r) if ($k !== $i) $rows[$k]['is_default'] = false;
      saveSetting('default_semester_id', $cur['id']);
    }
    writeTable($name, $rows);
    log_action($me, 'save ' . $name, $cur['id']);
    return $cur;
  });
}

function api_deleteRow($token = '', $name = '', $id = '') {
  if (!is_string($name)) throw new Exception('ลบตารางนี้ไม่ได้');
  $me = auth_user($token, EDITABLE[$name] ?? 'admin');
  if (!isset(EDITABLE[$name])) throw new Exception('ลบตารางนี้ไม่ได้');
  return with_lock(function () use ($me, $name, $id) {
    $rows = readTable($name);
    $i = find_row($rows, str($id));
    if ($i === null) return false;
    $target = $rows[$i];
    if ($name === 'OtAbsences') { assert_ot_teacher($me, $target['teacher_id']); assert_claim_open($target['round_id'], $target['teacher_id']); }
    if ($name === 'PlcSlots') assert_plc_can_edit($me, $target);
    if ($name === 'Plans') {
      if ($me['role'] === 'dept') assert_dept_can_edit($me, $target['group_id'], $target['semester_id']);
      writeTable('Sessions', array_values(array_filter(readTable('Sessions'), fn($s) => (string)$s['plan_id'] !== str($id))));
    }
    writeTable($name, array_values(array_filter($rows, fn($r) => (string)$r['id'] !== str($id))));
    log_action($me, 'delete ' . $name, $id);
    return true;
  });
}

/** นำเข้าหลายแถวจากการวาง (CSV/จาก Excel) */
function api_bulkImport($token = '', $name = '', $rows = [], $mode = '') {
  $me = auth_user($token, 'curriculum');
  if (!is_string($name) || !isset(EDITABLE[$name])) throw new Exception('นำเข้าตารางนี้ไม่ได้');
  return with_lock(function () use ($me, $name, $rows, $mode) {
    $existing = $mode === 'replace' ? [] : readTable($name);
    foreach ((array)$rows as $r) {
      $r = (array)$r;
      $o = ['id' => js_true($r['id'] ?? '') ? $r['id'] : new_id()];
      foreach (SCHEMA[$name] as $h) if ($h !== 'id') $o[$h] = $r[$h] ?? '';
      $existing[] = $o;
    }
    writeTable($name, $existing);
    log_action($me, 'bulkImport ' . $name, count((array)$rows) . ' แถว');
    return count((array)$rows);
  });
}

function api_saveSettings($token = '', $obj = []) {
  $me = auth_user($token, 'admin');
  $obj = (array)$obj;
  if (array_key_exists('site_url', $obj)) {
    $url = trim(str($obj['site_url']));
    if ($url !== '' && !preg_match('#^https?://[^\s"\'<>]+$#i', $url)) throw new Exception('URL ต้องขึ้นต้นด้วย http:// หรือ https:// และไม่มีช่องว่าง');
    if ($url !== '') $url = rtrim($url, '/') . '/';
    $obj['site_url'] = $url;
  }
  // ช่วงประกาศหยุดเรียนให้สอนออนไลน์: เก็บเป็น JSON ที่ตรวจรูปแบบวันที่แล้ว
  if (array_key_exists('teach_online_periods', $obj)) {
    $raw = $obj['teach_online_periods'];
    $obj['teach_online_periods'] = json_encode(teach_online_periods(is_array($raw) ? $raw : (array)json_decode(str($raw), true)), JSON_UNESCAPED_UNICODE);
  }
  return with_lock(function () use ($me, $obj) {
    foreach ($obj as $k => $v) saveSetting((string)$k, $v);
    log_action($me, 'saveSettings', implode(',', array_keys($obj)));
    return readSettings();
  });
}

/** คัดลอกแผนการเรียนจากภาคเรียนหนึ่งไปอีกภาคเรียน */
function api_copyPlans($token = '', $from = '', $to = '') {
  $me = auth_user($token, 'curriculum');
  return with_lock(function () use ($me, $from, $to) {
    $add = [];
    foreach (readTable('Plans') as $p) {
      if ((string)$p['semester_id'] !== str($from)) continue;
      $p['id'] = new_id(); $p['semester_id'] = $to; $add[] = $p;
    }
    appendRows('Plans', $add);
    log_action($me, 'copyPlans', str($from) . ' -> ' . str($to) . ' (' . count($add) . ')');
    return count($add);
  });
}

// ======================= คิวจัดตารางของแผนก =======================
/** คาบ PLC: ผู้ดูแลระบบแก้ได้ทุกแผนก ตัวแทนแผนกแก้ได้เฉพาะแผนกและครูในแผนกตัวเอง */
function assert_plc_can_edit(array $me, array $row): void {
  if (is_academic_manager($me)) return;
  $dept = (string)$me['department_id'];
  if ($me['role'] !== 'dept' || $dept === '' || (string)($row['department_id'] ?? '') !== $dept) throw new Exception('กำหนดคาบ PLC ได้เฉพาะแผนกตัวเอง');
  $tid = (string)($row['teacher_id'] ?? '');
  if ($tid === '') return;
  foreach (readTable('Teachers') as $t) if ((string)$t['id'] === $tid && (string)$t['department_id'] === $dept) return;
  throw new Exception('กำหนดคาบ PLC รายบุคคลได้เฉพาะครูในแผนกตัวเอง');
}

function assert_dept_can_edit(array $me, $groupId, $semesterId): void {
  if (is_academic_manager($me)) return;
  if ($me['role'] !== 'dept') throw new Exception('ไม่มีสิทธิ์จัดตาราง');
  $g = null;
  foreach (readTable('Groups') as $x) if ((string)$x['id'] === str($groupId)) { $g = $x; break; }
  if (!$g || (string)$g['department_id'] !== (string)$me['department_id']) throw new Exception('จัดได้เฉพาะกลุ่มเรียนของแผนกตัวเอง');
  assert_dept_window($me, $semesterId);
}

/** แผนนี้มีครูในแผนกของผู้ใช้เป็นผู้สอน เช่น แผนกสามัญสัมพันธ์สอนวิชาสามัญ/เรียนร่วมให้กลุ่มของแผนกอื่น */
function dept_teaches_plan(array $me, array $plan): bool {
  $teachers = idx_table('Teachers');
  foreach (explode(',', str($plan['teacher_ids'] ?? '')) as $id) {
    $t = $teachers[trim($id)] ?? null;
    if ($t && (string)$t['department_id'] === (string)$me['department_id']) return true;
  }
  return false;
}

/**
 * สิทธิ์วิชาการแผนกในการบันทึกแผน: กลุ่มของแผนกตัวเองทำได้ทุกอย่าง
 * กลุ่มของแผนกอื่นแก้ได้เฉพาะแถวที่ครูในแผนกตัวเองสอน และแก้ได้เฉพาะครู ห้อง จำนวนคาบ การแบ่งคาบ คาบใน/นอก และหมายเหตุ
 * โดยหลังแก้ต้องยังมีครูในแผนกตัวเองสอนอยู่ (เพิ่มหรือลบวิชาในแผนของแผนกอื่นไม่ได้)
 */
function assert_dept_can_save_plan(array $me, ?array $old, array $new): void {
  if ($me['role'] !== 'dept') return;
  $groups = idx_table('Groups');
  $mine = fn($gid) => (string)($groups[str($gid)]['department_id'] ?? '') === (string)$me['department_id'];
  $gid = array_key_exists('group_id', $new) ? $new['group_id'] : ($old['group_id'] ?? '');
  if ($mine($gid) && (!$old || $mine($old['group_id']))) {
    if ($old) assert_dept_can_edit($me, $old['group_id'], $old['semester_id']);
    assert_dept_can_edit($me, $gid, $new['semester_id'] ?? ($old['semester_id'] ?? ''));
    return;
  }
  if (!$old || !dept_teaches_plan($me, $old)) throw new Exception('จัดได้เฉพาะกลุ่มเรียนของแผนกตัวเอง หรือวิชาที่ครูในแผนกตัวเองเป็นผู้สอน');
  foreach (['group_id', 'semester_id', 'course_id', 'joint_key'] as $k) {
    if (array_key_exists($k, $new) && str($new[$k]) !== str($old[$k])) throw new Exception('วิชาในแผนของแผนกอื่นแก้ได้เฉพาะครู ห้อง จำนวนคาบ การแบ่งคาบ คาบใน/นอก และหมายเหตุ');
  }
  if (!dept_teaches_plan($me, array_merge($old, $new))) throw new Exception('ต้องมีครูในแผนกของคุณเป็นผู้สอนวิชานี้อย่างน้อย 1 คน');
  assert_dept_window($me, $old['semester_id']);
}

const PLAN_HOUR_TYPES = ['', 'out', 'none'];

/** บันทึกจำนวนชั่วโมงพร้อมประเภทแต่ละคาบ โดยไม่ย้าย/แบ่ง/ลบคาบสอน */
function api_planHourAllocation($token = '', $payload = []) {
  $me = auth_user($token);
  $data = (array)$payload;
  return with_lock(function () use ($me, $data) {
    $plans = readTable('Plans'); $sessions = readTable('Sessions');
    $ids = array_values(array_unique(array_map('str', (array)($data['plan_ids'] ?? []))));
    if (!$ids) throw new Exception('เลือกกลุ่มเรียนอย่างน้อย 1 กลุ่ม');
    $selected = array_values(array_filter($plans, fn($p) => in_array($p['id'], $ids, true)));
    if (count($selected) !== count($ids)) throw new Exception('ไม่พบแผนการเรียนที่เลือก');
    $anchor = str($data['anchor_plan_id'] ?? $selected[0]['id']);
    if (!in_array($anchor, $ids, true)) throw new Exception('ต้องเลือกกลุ่มผู้เรียนที่เปิดเข้ามาแก้ไข กรุณาเปิดกำหนดคาบของกลุ่มอื่นแยกต่างหาก');
    $lead = $plans[find_row($plans, $anchor)]; $ctx = ['courses' => idx_table('Courses')];
    $groupKey = sched_hour_group_key($lead, $sessions);
    foreach ($selected as $p) {
      if ($p['semester_id'] !== $lead['semester_id'] || $p['course_id'] !== $lead['course_id'] || $p['teacher_ids'] !== $lead['teacher_ids']) throw new Exception('เลือกได้เฉพาะวิชา ภาคเรียน และชุดครูผู้สอนเดียวกัน');
      if (sched_hour_group_key($p, $sessions) !== $groupKey) throw new Exception('กำหนดได้เฉพาะกลุ่มผู้เรียนชุดเดียวกันที่เรียนร่วมวันและคาบเดียวกันครบทุกช่วง กรุณาแยกกำหนดกลุ่มที่เรียนคนละเวลา');
      if ($me['role'] === 'teacher') {
        $teacher = idx_table('Teachers')[$me['teacher_id']] ?? null;
        $group = idx_table('Groups')[$p['group_id']] ?? null;
        if (!$teacher || !$group || !in_array((string)$me['teacher_id'], sched_ids($p['teacher_ids']), true) || $group['department_id'] === $teacher['department_id']) throw new Exception('ตั้งได้เฉพาะวิชาที่ตนสอนให้แผนกอื่น');
      } else {
        if (!in_array($me['role'], ['dept', 'admin', 'curriculum'], true)) throw new Exception('ไม่มีสิทธิ์กำหนดคาบใน/นอก');
        assert_dept_can_save_plan($me, $p, []);
      }
    }
    $slotTypes = (array)($data['slot_types'] ?? []);
    $known = [];
    foreach ($sessions as &$s) if (in_array($s['plan_id'], $ids, true)) {
      $known[] = $s['id'];
      $types = $slotTypes[$s['id']] ?? null;
      if (!is_array($types) || !array_is_list($types) || count($types) !== (int)num($s['length']) || array_diff($types, ['in', 'out'])) throw new Exception('เลือกใน/นอกให้ครบทุกคาบตามตารางล่าสุด แล้วบันทึกใหม่');
      $plan = $plans[find_row($plans, $s['plan_id'])];
      if (sched_is_workplace($plan, $ctx) && array_diff($types, ['in'])) throw new Exception('คาบสถานประกอบการกำหนดได้เฉพาะคาบใน และนำมาเบิกไม่ได้');
      $s['hour_types'] = json_encode($types);
      $s['hour_type'] = count(array_unique($types)) === 1 ? $types[0] : '';
    }
    unset($s);
    if (array_diff(array_keys($slotTypes), $known)) throw new Exception('ตารางเปลี่ยนไปแล้ว กรุณาเปิดแบบฟอร์มใหม่');
    foreach ($plans as &$p) if (in_array($p['id'], $ids, true)) {
      $p['teaching_weeks'] = str($data['weeks'] ?? '');
      $p['hours_in'] = str($data['hours_in'] ?? '');
      $p['hours_out'] = str($data['hours_out'] ?? '');
      $p['hour_type'] = num($p['hours_in']) === 0 ? 'out' : '';
      $error = sched_allocation_error($p, $sessions, $ctx);
      if ($error !== '') throw new Exception($error);
    }
    unset($p);
    // ชุดเรียนร่วมเวลาเดียวกันต้องเลือกประเภทตรงกัน เพื่อไม่ให้ยอดรวมครูนับผิด
    $jointSlots = [];
    foreach ($sessions as $s) {
      $p = find_row($plans, $s['plan_id']); if ($p === null) continue; $p = $plans[$p];
      if (!$p['joint_key'] || $p['semester_id'] !== $lead['semester_id']) continue;
      foreach (sched_hour_types($s, $p) as $k => $type) {
        $key = $p['joint_key'].'|'.$s['day'].'|'.(num($s['start'])+$k);
        $jointSlots[$key]['types'][$type] = true;
        if (in_array($s['plan_id'], $ids, true)) $jointSlots[$key]['selected'] = true;
      }
    }
    foreach ($jointSlots as $slot) if (!empty($slot['selected']) && count($slot['types']) > 1) throw new Exception('กลุ่มที่เรียนร่วมเวลาเดียวกันต้องกำหนดใน/นอกให้ตรงกัน กรุณาเลือกกลุ่มเรียนร่วมให้ครบ');
    writeTable('Plans', $plans); writeTable('Sessions', $sessions);
    log_action($me, 'กำหนดชั่วโมงใน/นอก', ['plans' => $ids, 'weeks' => $data['weeks'], 'in' => $data['hours_in'], 'out' => $data['hours_out']]);
    return count($ids);
  });
}

/**
 * ครูที่สอนกลุ่มของแผนกอื่น (เช่น ครูสามัญ) ตั้งคาบใน/คาบนอกของวิชาที่ตัวเองสอนได้
 * ใช้กับทุกกลุ่มที่เรียนร่วมวิชานี้กับครูคนเดียวกัน เพราะเป็นคาบชุดเดียวกัน
 */
function api_planHourType($token = '', $planId = '', $hourType = '') {
  $me = auth_user($token);
  $hourType = str($hourType);
  if (!in_array($hourType, PLAN_HOUR_TYPES, true)) throw new Exception('ประเภทคาบไม่ถูกต้อง');
  $tid = (string)($me['teacher_id'] ?? '');
  if ($tid === '') throw new Exception('บัญชีนี้ยังไม่ได้ผูกกับรายชื่อครู');
  return with_lock(function () use ($me, $planId, $hourType, $tid) {
    $rows = readTable('Plans');
    $i = find_row($rows, str($planId));
    if ($i === null) throw new Exception('ไม่พบวิชาในแผน');
    if (sched_is_workplace($rows[$i], ['courses' => idx_table('Courses')]) && $hourType !== '') throw new Exception('คาบสถานประกอบการต้องเป็นคาบใน และนำมาเบิกไม่ได้');
    $teacher = idx_table('Teachers')[$tid] ?? null;
    $group = idx_table('Groups')[(string)$rows[$i]['group_id']] ?? null;
    $teaches = fn($p) => in_array($tid, array_map('trim', explode(',', (string)$p['teacher_ids'])), true);
    if (!$teacher || !$teaches($rows[$i])) throw new Exception('ตั้งได้เฉพาะวิชาที่คุณเป็นผู้สอน');
    if (!$group || (string)$group['department_id'] === (string)$teacher['department_id']) throw new Exception('วิชาในกลุ่มของแผนกตัวเอง ให้วิชาการแผนกเป็นผู้ตั้ง');
    $sessions = readTable('Sessions');
    $key = sched_hour_group_key($rows[$i], $sessions);
    $n = 0;
    foreach ($rows as $k => $p) {
      $same = $k === $i || (sched_hour_group_key($p, $sessions) === $key && $teaches($p));
      if ($same) { $rows[$k]['hour_type'] = $hourType; $n++; }
    }
    writeTable('Plans', $rows);
    log_action($me, 'ตั้งคาบใน/คาบนอก', $rows[$i]['id'] . ' ' . ($hourType ?: 'in'));
    return $n;
  });
}

/** คิวจัดตารางของแผนกผู้ใช้ ไม่ได้กำหนดคิว = จัดได้ตลอด */
function assert_dept_window(array $me, $semesterId): void {
  $wins = array_filter(readTable('Windows'), fn($w) => (string)$w['department_id'] === (string)$me['department_id'] && (string)$w['semester_id'] === str($semesterId));
  if (!$wins) return; // ไม่ได้กำหนดคิว = จัดได้ตลอด
  $today = date('Y-m-d');
  foreach ($wins as $w) {
    if (($w['start_date'] === '' || $today >= $w['start_date']) && ($w['end_date'] === '' || $today <= $w['end_date'])) return;
  }
  throw new Exception('ยังไม่ถึงคิวจัดตารางของแผนก หรือหมดเวลาแล้ว');
}
