// Run: node scripts/test-ot-level-totals.cjs
// ใบเบิกรายสัปดาห์ของทั้ง ปวช. และ ปวส. ต้องแสดงคาบสอนครบทุกคาบ แม้คาบอีกระดับถูกเลือกเบิก แต่ยอดเงินคิดเฉพาะระดับของใบ
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const path = require('node:path');
const root = path.resolve(__dirname, '..');
const scope = { NAV: [], VIEWS: {}, window: {}, console };
vm.createContext(scope);
vm.runInContext(fs.readFileSync(path.join(root, 'views/OtCore.js'), 'utf8'), scope);
vm.runInContext(fs.readFileSync(path.join(root, 'views/OtApp.html'), 'utf8').match(/<script>([\s\S]*?)<\/script>/)[1], scope);

// [วัน, คาบแรก, คาบสุดท้าย, วิชา, ระดับ, L = ภาระ / C = เบิก] คาบ 1 = 08.00 (คาบ 5 = พักกลางวัน)
const plan = [
  [0, 3, 4, '30105-2030', 'vs', 'L'], [0, 6, 8, '30105-2030', 'vs', 'L'], [0, 9, 10, '30105-2018', 'vs', 'L'],
  [1, 1, 4, '20105-2014', 'vc', 'L'], [1, 7, 10, '20105-2003', 'vc', 'C'],
  [2, 1, 4, '20105-2011', 'vc', 'C'], [2, 7, 8, '20000-2004', 'vc', 'L'], [2, 9, 11, '30105-2018', 'vs', 'C'],
  [3, 1, 4, '20105-2032', 'vc', 'L'], [3, 6, 10, '20105-2022', 'vc', 'L'], [3, 11, 12, '30105-2028', 'vs', 'L'],
  [4, 1, 4, '20100-1007', 'vc', 'L'], [4, 6, 9, '20105-2015', 'vc', 'L'], [4, 10, 12, '30105-2028', 'vs', 'L'],
];
const round = { start_date: '2026-11-16', end_date: '2026-11-22', week_start_date: '2026-10-19', semester_id: 'sem' };
const week = JSON.parse(JSON.stringify(scope.Ot.weeksOf(round)))[0];
const sel = {}, courses = {};
week.items = []; week.subQuota = {};
for (const [day, from, to, code, level, pick] of plan) {
  courses[code] = { code, name: code };
  for (let period = from; period <= to; period++) {
    const key = [week.dates[day], code, period].join('|');
    sel[key] = pick;
    week.items.push({ key, date: week.dates[day], day, period, session_id: code, course_id: code, group_id: level, group_ids: [level], level, kind: 'practice', students: 12, blocked: '', absent: '', sub: '' });
  }
}
const sch = scope.Ot.scheme({ id: 'sch', name: 'Test', total_cap: '12', cap_method: 'free', vc_enabled: 'true', vc_load: '0', vc_min: '0', vc_max: '12', vc_rate: '200', vs_enabled: 'true', vs_load: '0', vs_min: '0', vs_max: '12', vs_rate: '270' });
const data = { round, teacher: { id: 't', name: 'Teacher' }, weeks: [week], allSchemes: [sch], perHead: [], cap: 12, refAmount: 0 };
scope.S = { sem: 'sem', settings: { periods_per_day: 12 }, days: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], D: { Teachers: [], Groups: [], LockedSlots: [] } };
scope.IDX = { Semesters: { sem: { term: '2', year: '2569' } }, Courses: courses, Groups: { vc: {}, vs: {} } };
scope.Grid = { lockedMap: () => ({}), periodNo: (_, p) => p, deptHead: () => ({}), deptHeadTitle: () => '', periodTimes: () => Array.from({ length: 12 }, (_, i) => [(i + 8) + ':00', (i + 9) + ':00']) };
scope.esc = v => String(v || '');
scope.groupCode = id => id;
scope.courseOf = id => courses[id];
scope.deptName = () => '';
Object.assign(scope.OT, { data, scheme: 'sch', ph: {} });

function sheets(picks) {
  scope.OT.sel = { [week.index]: picks };
  const html = scope.claimPrintHtml(data, sch, [{ week, result: scope.weekEval(week) }]);
  const out = {};
  for (const page of html.split('<div class="otf-page ').filter(p => p.startsWith('otf-week'))) {
    const cells = label => page.split('>' + label + '</td>')[1].split('</tr>')[0].match(/<td[^>]*>[^<]*/g).map(c => c.replace(/<td[^>]*>/, ''));
    out[page.includes(' ปวช."') ? 'vc' : 'vs'] = { page, sum: cells('รวมคาบสอน'), all: cells('รวมคาบสอนทั้งหมด') };
  }
  return out;
}

const both = sheets(sel);
assert.deepEqual(both.vc.sum.slice(0, 5), ['23', '15', '8', '', '1,600']);
assert.deepEqual([both.vc.all[0], both.vc.all[2]], ['46', '1,600']);
assert.deepEqual(both.vs.sum.slice(0, 5), ['31', '12', '3', '', '810']);
assert.deepEqual([both.vs.all[0], both.vs.all[2]], ['46', '810']);
assert.equal(both.vc.page.split('<td>30105-2018</td>').length - 1, 2);

// เบิกระดับเดียว ยอดรวมคาบยังครบเหมือนเดิม
const one = sheets(Object.fromEntries(Object.entries(sel).map(([k, v]) => [k, k.includes('30105') ? 'L' : v])));
assert.deepEqual(Object.keys(one), ['vc']);
assert.deepEqual([one.vc.all[0], one.vc.all[2]], ['46', '1,600']);

// คาบอีกระดับที่ครูลา หรือห้ามเบิก ยังไม่นับ
week.items.filter(it => it.date === week.dates[2] && it.level === 'vs').forEach((it, i) => { if (i) it.blocked = 'วันหยุด'; else it.absent = 'ลา'; });
assert.equal(sheets(sel).vc.all[0], '43');
console.log('PASS: both level sheets show all 46 periods; money stays per level; absent/blocked excluded');
