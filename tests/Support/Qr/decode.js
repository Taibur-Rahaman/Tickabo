// Test helper: decodes a QR module matrix with the scanner's own vendored jsQR. stdin: {"m": ["0101...", ...]}
const path = require('path');
const jsQR = require(path.join(__dirname, '../../../public/scanner-assets/vendor/jsQR.js'));
const { m } = JSON.parse(require('fs').readFileSync(0, 'utf8'));
const n = m.length, q = 4, sc = 4, W = (n + 2 * q) * sc;
const px = new Uint8ClampedArray(W * W * 4).fill(255);
for (let y = 0; y < n; y++) for (let x = 0; x < n; x++) if (m[y][x] === '1')
  for (let dy = 0; dy < sc; dy++) for (let dx = 0; dx < sc; dx++) {
    const i = (((y + q) * sc + dy) * W + (x + q) * sc + dx) * 4; px[i] = px[i + 1] = px[i + 2] = 0;
  }
const r = jsQR(px, W, W);
process.stdout.write(JSON.stringify({ data: r ? r.data : null }));
