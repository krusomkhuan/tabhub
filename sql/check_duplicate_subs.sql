-- ตรวจรายการสอนแทน/สอนชดเชยที่ลงซ้ำ (คาบเดียวกัน วันเดียวกัน) — อ่านอย่างเดียว ไม่แก้ข้อมูล
-- วิธีใช้: เปิด phpMyAdmin บนเซิร์ฟเวอร์ > เลือกฐานข้อมูล TabHub > แท็บ SQL > วางทีละคำสั่งแล้วกด Go

-- (1) สรุป: กี่คาบที่ถูกลงซ้ำ และกี่รายการ
SELECT COUNT(*) AS `คาบที่ถูกลงซ้ำ`, SUM(n) AS `รายการที่เกี่ยวข้อง`, SUM(n) - COUNT(*) AS `รายการเกิน`
FROM (
  SELECT session_id, LEFT(original_date, 10) d, COUNT(*) n
  FROM OtSubs
  WHERE IFNULL(status, '') <> 'cancelled'
  GROUP BY session_id, LEFT(original_date, 10)
  HAVING COUNT(*) > 1
) x;

-- (2) รายละเอียดทุกรายการที่ซ้ำ เรียงตามคาบ แล้วตามเวลาที่บันทึก (รายการแรกของแต่ละกลุ่มคือคนลงก่อน)
SELECT
  LEFT(s.original_date, 10)            AS `วันที่คาบเดิม`,
  c.code                               AS `รหัสวิชา`,
  c.name                               AS `ชื่อวิชา`,
  g.name                               AS `กลุ่มเรียน`,
  IF(s.type = 'makeup', 'ชดเชย', 'สอนแทน') AS `ประเภท`,
  t0.name                              AS `ครูผู้สอนเดิม`,
  t1.name                              AS `ครูผู้สอนแทน/ชดเชย`,
  LEFT(s.date, 10)                     AS `วันที่สอน`,
  s.start + 1                          AS `เริ่มคาบที่`,
  s.length                             AS `จำนวนคาบ`,
  s.created_by                         AS `ผู้บันทึก`,
  s.created_at                         AS `เวลาบันทึก`,
  s.id                                 AS `รหัสรายการ`
FROM OtSubs s
JOIN (
  SELECT session_id, LEFT(original_date, 10) d
  FROM OtSubs
  WHERE IFNULL(status, '') <> 'cancelled'
  GROUP BY session_id, LEFT(original_date, 10)
  HAVING COUNT(*) > 1
) dup ON dup.session_id = s.session_id AND dup.d = LEFT(s.original_date, 10)
LEFT JOIN Courses  c  ON c.id  = s.course_id
LEFT JOIN `Groups` g  ON g.id  = s.group_id
LEFT JOIN Teachers t0 ON t0.id = s.original_teacher_id
LEFT JOIN Teachers t1 ON t1.id = s.teacher_id
WHERE IFNULL(s.status, '') <> 'cancelled'
ORDER BY LEFT(s.original_date, 10), s.session_id, s.created_at;
