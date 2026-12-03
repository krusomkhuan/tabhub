// ตรวจสอนแทน/สอนชดเชยที่ลงซ้ำ (อ่านอย่างเดียว ไม่แก้ข้อมูล)
// วิธีใช้: เปิด TabHub ที่เข้าสู่ระบบแล้ว > กด F12 > แท็บ Console > วางทั้งหมดแล้วกด Enter
// (ถ้า Chrome ไม่ให้วาง ให้พิมพ์ allow pasting แล้วกด Enter ก่อน)
(async function () {
  var rounds = (S.D.OtRounds || []).slice().sort(function (a, b) { return a.start_date < b.start_date ? -1 : 1; });
  var all = [];
  for (var i = 0; i < rounds.length; i++) {
    var rows = await api('otListSubs', S.token, rounds[i].id);
    rows.forEach(function (r) { r._round = rounds[i].name; });
    all = all.concat(rows);
  }
  var active = all.filter(function (r) { return r.status !== 'cancelled' && r.status !== 'deleted'; });
  var groups = {};
  active.forEach(function (r) { var k = r.session_id + '|' + String(r.original_date).slice(0, 10); (groups[k] = groups[k] || []).push(r); });
  var dupKeys = Object.keys(groups).filter(function (k) { return groups[k].length > 1; });
  var out = [];
  dupKeys.forEach(function (k, gi) {
    groups[k].sort(function (a, b) { return String(a.created_at) < String(b.created_at) ? -1 : 1; }).forEach(function (r, j) {
      var c = courseOf(r.course_id);
      out.push({
        กลุ่ม: gi + 1, ลำดับ: j === 0 ? 'ลงก่อน' : 'ซ้ำ', รอบ: r._round, วันที่คาบเดิม: String(r.original_date).slice(0, 10),
        วิชา: c.code + ' ' + c.name, กลุ่มเรียน: groupCode(r.group_id), ประเภท: r.type === 'makeup' ? 'ชดเชย' : 'สอนแทน',
        ครูเดิม: nm('Teachers', r.original_teacher_id), ผู้สอน: nm('Teachers', r.teacher_id),
        วันที่สอน: String(r.date).slice(0, 10), คาบ: (Number(r.start) + 1) + '-' + (Number(r.start) + Number(r.length)),
        ผู้บันทึก: r.created_by, เวลาบันทึก: r.created_at, id: r.id
      });
    });
  });
  var summary = { รอบทั้งหมด: rounds.length, รายการทั้งหมด: all.length, ใช้งานอยู่: active.length, คาบที่ลงซ้ำ: dupKeys.length, รายการเกิน: out.length - dupKeys.length };
  console.log('สรุป', summary);
  console.table(out);
  try { copy(JSON.stringify({ summary: summary, rows: out })); console.log('คัดลอกผลไว้ในคลิปบอร์ดแล้ว — วางส่งให้ Claude ได้เลย'); } catch (e) {}
})();
