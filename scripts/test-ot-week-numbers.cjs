// Run: node scripts/test-ot-week-numbers.cjs [path-to-php]
// Check semester week labels while preserving existing claim keys and amounts.
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const plain = value => JSON.parse(JSON.stringify(value));
const scope = { NAV: [], VIEWS: {}, window: {}, console };
vm.createContext(scope);
vm.runInContext(fs.readFileSync(path.join(root, 'views/OtCore.js'), 'utf8'), scope);
vm.runInContext(fs.readFileSync(path.join(root, 'views/OtApp.html'), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1], scope);
const rounds = [
  { start_date: '2026-10-19', end_date: '2026-11-15', week_start_date: '2026-10-19' },
  { start_date: '2026-11-16', end_date: '2026-12-13', week_start_date: '2026-10-19' },
  { start_date: '2026-12-14', end_date: '2027-01-10', week_start_date: '2026-10-19' },
  // Partial first week and a round beginning midweek.
  { start_date: '2026-11-18', end_date: '2026-12-13', week_start_date: '2026-10-21' },
  { start_date: '2026-11-16', end_date: '2026-12-13' },
];
const weeks = rounds.map(round => plain(scope.Ot.weeksOf(round)));
for (const [i, first] of [1, 5, 9, 5, 1].entries()) {
  assert.deepEqual(weeks[i].map(w => w.number), [first, first + 1, first + 2, first + 3]);
  assert.deepEqual(weeks[i].map(w => w.index), [1, 2, 3, 4]);
}
const schemeRow = { id: 'sch', name: 'Test', total_cap: '12', cap_method: 'free', vc_enabled: 'true', vc_load: '0', vc_min: '0', vc_max: '12', vc_rate: '60' };
const sch = scope.Ot.scheme(schemeRow);
const data = {
  round: { ...rounds[1], semester_id: 'sem' }, teacher: { id: 't', name: 'Teacher' },
  weeks: weeks[1].map(w => ({ ...w, items: [{ key: w.dates[0] + '|session|1', date: w.dates[0], day: 0, period: 1, session_id: 'session', course_id: 'c', group_id: 'g', group_ids: ['g'], level: 'vc', kind: 'theory', students: 30, blocked: '', absent: '', sub: '' }], subQuota: {} })),
  allSchemes: [sch], perHead: [], cap: 12, refAmount: 0,
};
scope.S = { sem: 'sem', settings: { periods_per_day: 1 }, days: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], D: { Teachers: [], Groups: [], LockedSlots: [] } };
scope.IDX = { Semesters: { sem: { term: '2', year: '2569' } }, Courses: { c: { code: 'C', name: 'Course' } }, Groups: { g: {} } };
scope.Grid = { lockedMap: () => ({}), periodNo: (_, p) => p, deptHead: () => ({}), deptHeadTitle: () => '', periodTimes: () => [{ start: '08:00', end: '09:00' }] };
scope.esc = value => String(value || '');
scope.groupCode = id => id;
scope.courseOf = id => scope.IDX.Courses[id];
scope.deptName = () => '';
scope.OT.data = data;
scope.OT.scheme = 'sch';
const saved = Object.fromEntries(data.weeks.map(w => [w.index, { sel: { [w.items[0].key]: 'C' }, ph: {} }]));
data.claim = { scheme_id: 'sch', status: 'locked', weeks: saved };
scope.OT.sel = Object.fromEntries(Object.entries(saved).map(([k, w]) => [k, w.sel]));
scope.OT.ph = {};
const evaluated = data.weeks.map(w => ({ week: w, result: scope.weekEval(w) }));
assert.equal(evaluated.reduce((n, x) => n + x.result.amount, 0), 240);
for (const [i, w] of data.weeks.entries()) {
  const html = scope.weekHtml(w, evaluated[i].result, true);
  assert(html.includes('สัปดาห์ที่ ' + w.number + ' <span'));
  assert(html.includes('data-w="' + w.index + '"'));
  assert.equal(html.includes('data-wcopy='), i > 0);
  if (i) assert(html.includes('ใช้ตามสัปดาห์ที่ ' + (w.number - 1)));
}
const print = scope.claimPrintHtml(data, sch, evaluated);
assert(!print.includes('receipt-draft'));
for (const n of [5, 6, 7, 8]) {
  assert(print.includes('data-sheet="สัปดาห์ที่ ' + n + ' ปวช."'));
  assert(print.includes('สัปดาห์ที่ <b>' + n + '</b>'));
  assert(print.includes('<p>สัปดาห์ที่ ' + n + ' &nbsp;ระหว่างวันที่'));
}
scope.copyWeek(1, 2);
assert.deepEqual(plain(scope.OT.sel[2]), saved[2].sel);
let submitted;
scope.api = (...args) => { submitted = args; return Promise.resolve({ ok: true }); };
scope.toast = () => {};
scope.loadClaim = () => {};
scope.saveClaim(false);
assert.deepEqual(plain(submitted[4].weeks), saved);

// Exercise PHP with in-memory tables; no production database reads or writes.
const php = `<?php
require 'src/compat.php'; require 'src/core.php'; require 'src/ot.php'; require 'src/api_ot.php';
Tbl::$cache['Courses'] = [];
Tbl::$cache['Settings'] = [];
$rounds = json_decode('${JSON.stringify(rounds)}', true);
$data = json_decode('${JSON.stringify(data)}', true);
$saved = json_decode('${JSON.stringify(saved)}', true);
$original = ot_evaluate($data, 'sch', $saved);
foreach ($data['weeks'] as &$w) $w['items'][0]['blocked'] = 'Blocked'; unset($w);
$invalid = ot_evaluate($data, 'sch', $saved);
Tbl::$cache['Semesters'] = [['id' => 'sem', 'start_date' => '2026-10-19']];
Tbl::$cache['OtRounds'] = [['id' => 'other', 'semester_id' => 'other', 'start_date' => '2025-01-01'], ['id' => 'b', 'semester_id' => 'sem', 'start_date' => '2026-11-16'], ['id' => 'a', 'semester_id' => 'sem', 'start_date' => '2026-10-19']];
$start = ot_round_week_start($data['round']);
Tbl::$cache['Semesters'][0]['start_date'] = '';
echo json_encode(['weeks' => array_map('ot_weeks_of', $rounds), 'original' => $original, 'errors' => $invalid['errors'], 'start' => $start, 'fallback' => ot_round_week_start($data['round'])]);`;
const result = spawnSync(process.argv[2] || 'php', [], { cwd: root, input: php, encoding: 'utf8' });
assert.equal(result.status, 0, result.stderr + result.stdout);
const output = JSON.parse(result.stdout);
assert.deepEqual(output.weeks, weeks);
assert.equal(output.original.amount, 240);
assert.deepEqual(Object.keys(output.original.weeks), ['1', '2', '3', '4']);
for (const n of [5, 6, 7, 8]) assert(output.errors.some(e => e.startsWith('สัปดาห์ที่ ' + n + ':')));
assert.equal(output.start, '2026-10-19');
assert.equal(output.fallback, '2026-10-19');
console.log('PASS: PHP/JS week labels, partial weeks, year boundary, round fallback, editor/copy labels, print/Excel labels, saved keys and amounts');
