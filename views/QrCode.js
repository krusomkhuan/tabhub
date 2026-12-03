/* ===================== สร้าง QR Code ในเบราว์เซอร์ (ไม่ส่งลิงก์ไปบริการภายนอก) =====================
   รองรับข้อความแบบไบต์ (UTF-8) ระดับแก้ผิด M รุ่น 1–10 (ประมาณ 210 ไบต์) พอสำหรับลิงก์ทั่วไป
   ตามมาตรฐาน ISO/IEC 18004 ใช้: QR.canvas('https://...', 8) คืน <canvas> ที่มีขอบว่างรอบ 4 ช่อง */
var QR = (function () {
  // ระดับ M: [จำนวน EC ต่อบล็อก, บล็อกกลุ่ม 1, ข้อมูลต่อบล็อกกลุ่ม 1, บล็อกกลุ่ม 2, ข้อมูลต่อบล็อกกลุ่ม 2]
  var EC_M = [null, [10, 1, 16, 0, 0], [16, 1, 28, 0, 0], [26, 1, 44, 0, 0], [18, 2, 32, 0, 0], [24, 2, 43, 0, 0],
    [16, 4, 27, 0, 0], [18, 4, 31, 0, 0], [22, 2, 38, 2, 39], [22, 3, 36, 2, 37], [26, 4, 43, 1, 44]];
  var ALIGN = [null, [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];

  function gfMul(x, y) { var z = 0; for (var i = 7; i >= 0; i--) { z = (z << 1) ^ ((z >>> 7) * 0x11D); z ^= ((y >>> i) & 1) * x; } return z & 0xFF; }
  function rsDivisor(deg) {
    var r = []; for (var i = 0; i < deg - 1; i++) r.push(0); r.push(1);
    var root = 1;
    for (i = 0; i < deg; i++) {
      for (var j = 0; j < r.length; j++) { r[j] = gfMul(r[j], root); if (j + 1 < r.length) r[j] ^= r[j + 1]; }
      root = gfMul(root, 0x02);
    }
    return r;
  }
  function rsRemainder(data, div) {
    var r = div.map(function () { return 0; });
    data.forEach(function (b) {
      var f = b ^ r.shift(); r.push(0);
      div.forEach(function (c, i) { r[i] ^= gfMul(c, f); });
    });
    return r;
  }
  function utf8(s) { var u = unescape(encodeURIComponent(s)), a = []; for (var i = 0; i < u.length; i++) a.push(u.charCodeAt(i)); return a; }

  function encode(text) {
    var bytes = utf8(text), ver, e;
    for (ver = 1; ver <= 10; ver++) {
      e = EC_M[ver];
      var cap = e[1] * e[2] + e[3] * e[4], need = 4 + (ver < 10 ? 8 : 16) + bytes.length * 8;
      if (need <= cap * 8) break;
    }
    if (ver > 10) throw new Error('ลิงก์ยาวเกินไปสำหรับ QR Code');
    var dataLen = e[1] * e[2] + e[3] * e[4];
    // บิตข้อมูล: โหมดไบต์ 0100, ความยาว, ข้อมูล, ตัวจบ แล้วเติมให้เต็ม
    var bits = [];
    function put(v, n) { for (var i = n - 1; i >= 0; i--) bits.push((v >>> i) & 1); }
    put(4, 4); put(bytes.length, ver < 10 ? 8 : 16); bytes.forEach(function (b) { put(b, 8); });
    put(0, Math.min(4, dataLen * 8 - bits.length));
    while (bits.length % 8) bits.push(0);
    var cw = [];
    for (var i = 0; i < bits.length; i += 8) { var v = 0; for (var j = 0; j < 8; j++) v = (v << 1) | bits[i + j]; cw.push(v); }
    for (var pad = 0xEC; cw.length < dataLen; pad ^= 0xEC ^ 0x11) cw.push(pad);
    // แบ่งบล็อก คำนวณ Reed-Solomon แล้วสลับข้อมูลระหว่างบล็อก
    var blocks = [], pos = 0, div = rsDivisor(e[0]);
    for (i = 0; i < e[1] + e[3]; i++) {
      var n = i < e[1] ? e[2] : e[4], d = cw.slice(pos, pos + n); pos += n;
      blocks.push({ d: d, ec: rsRemainder(d, div) });
    }
    var out = [], maxD = Math.max(e[2], e[4]);
    for (i = 0; i < maxD; i++) blocks.forEach(function (b) { if (i < b.d.length) out.push(b.d[i]); });
    for (i = 0; i < e[0]; i++) blocks.forEach(function (b) { out.push(b.ec[i]); });
    return draw(ver, out);
  }

  function draw(ver, data) {
    var size = ver * 4 + 17, M = [], F = [], x, y, i;
    for (y = 0; y < size; y++) { M.push(new Array(size).fill(false)); F.push(new Array(size).fill(false)); }
    function set(x, y, dark) { M[y][x] = dark; F[y][x] = true; }
    for (i = 0; i < size; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0); }
    [[3, 3], [size - 4, 3], [3, size - 4]].forEach(function (c) {
      for (var dy = -4; dy <= 4; dy++) for (var dx = -4; dx <= 4; dx++) {
        var d = Math.max(Math.abs(dx), Math.abs(dy)), xx = c[0] + dx, yy = c[1] + dy;
        if (xx >= 0 && xx < size && yy >= 0 && yy < size) set(xx, yy, d !== 2 && d !== 4);
      }
    });
    var al = ALIGN[ver], last = al.length - 1;
    al.forEach(function (ay, a) { al.forEach(function (ax, b) {
      if ((a === 0 && b === 0) || (a === 0 && b === last) || (a === last && b === 0)) return;
      for (var dy = -2; dy <= 2; dy++) for (var dx = -2; dx <= 2; dx++) set(ax + dx, ay + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
    }); });
    function format(mask) {
      var d = (0 << 3) | mask, r = d; // ระดับ M = 00
      for (var k = 0; k < 10; k++) r = (r << 1) ^ ((r >>> 9) * 0x537);
      var b = ((d << 10) | r) ^ 0x5412, bit = function (k) { return ((b >>> k) & 1) !== 0; };
      for (k = 0; k <= 5; k++) set(8, k, bit(k));
      set(8, 7, bit(6)); set(8, 8, bit(7)); set(7, 8, bit(8));
      for (k = 9; k < 15; k++) set(14 - k, 8, bit(k));
      for (k = 0; k < 8; k++) set(size - 1 - k, 8, bit(k));
      for (k = 8; k < 15; k++) set(8, size - 15 + k, bit(k));
      set(8, size - 8, true);
    }
    format(0);
    if (ver >= 7) {
      var r = ver;
      for (i = 0; i < 12; i++) r = (r << 1) ^ ((r >>> 11) * 0x1F25);
      var vb = (ver << 12) | r;
      for (i = 0; i < 18; i++) { var bt = ((vb >>> i) & 1) !== 0, a = size - 11 + i % 3, c = Math.floor(i / 3); set(a, c, bt); set(c, a, bt); }
    }
    // วางข้อมูลแบบซิกแซกจากมุมขวาล่าง ข้ามคอลัมน์ 6
    var k2 = 0;
    for (var right = size - 1; right >= 1; right -= 2) {
      if (right === 6) right = 5;
      for (var vert = 0; vert < size; vert++) for (var j = 0; j < 2; j++) {
        x = right - j; var up = ((right + 1) & 2) === 0; y = up ? size - 1 - vert : vert;
        if (!F[y][x] && k2 < data.length * 8) { M[y][x] = ((data[k2 >>> 3] >>> (7 - (k2 & 7))) & 1) !== 0; k2++; }
      }
    }
    var MASKS = [
      function (x, y) { return (x + y) % 2 === 0; }, function (x, y) { return y % 2 === 0; }, function (x) { return x % 3 === 0; },
      function (x, y) { return (x + y) % 3 === 0; }, function (x, y) { return (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; },
      function (x, y) { return x * y % 2 + x * y % 3 === 0; }, function (x, y) { return (x * y % 2 + x * y % 3) % 2 === 0; },
      function (x, y) { return ((x + y) % 2 + x * y % 3) % 2 === 0; }];
    function applyMask(m) { for (var yy = 0; yy < size; yy++) for (var xx = 0; xx < size; xx++) if (!F[yy][xx] && MASKS[m](xx, yy)) M[yy][xx] = !M[yy][xx]; }
    // เลือกหน้ากากที่ได้คะแนนโทษน้อยที่สุด (กฎแถวสีเดียวกันยาว บล็อก 2x2 และสัดส่วนสีดำ)
    function penalty() {
      var p = 0, dark = 0, xx, yy;
      for (yy = 0; yy < size; yy++) {
        var runR = 1, runC = 1;
        for (xx = 0; xx < size; xx++) {
          if (M[yy][xx]) dark++;
          if (xx > 0) {
            if (M[yy][xx] === M[yy][xx - 1]) { runR++; if (runR === 5) p += 3; else if (runR > 5) p++; } else runR = 1;
            if (M[xx][yy] === M[xx - 1][yy]) { runC++; if (runC === 5) p += 3; else if (runC > 5) p++; } else runC = 1;
          }
          if (xx > 0 && yy > 0 && M[yy][xx] === M[yy][xx - 1] && M[yy][xx] === M[yy - 1][xx] && M[yy][xx] === M[yy - 1][xx - 1]) p += 3;
        }
      }
      return p + Math.floor(Math.abs(dark * 20 - size * size * 10) / (size * size)) * 10;
    }
    var best = 0, bestP = Infinity;
    for (var m = 0; m < 8; m++) { applyMask(m); format(m); var pp = penalty(); if (pp < bestP) { bestP = pp; best = m; } applyMask(m); }
    applyMask(best); format(best);
    return M;
  }

  function canvas(text, scale) {
    var M = encode(text), q = 4, s = scale || 8, n = M.length + q * 2, c = document.createElement('canvas');
    c.width = c.height = n * s;
    var g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.fillStyle = '#000';
    M.forEach(function (row, y) { row.forEach(function (d, x) { if (d) g.fillRect((x + q) * s, (y + q) * s, s, s); }); });
    return c;
  }
  return { encode: encode, canvas: canvas };
})();
