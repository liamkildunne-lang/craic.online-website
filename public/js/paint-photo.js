// Turns a photo into a little watercolour like the pub postcards: flat washes, fine ink lines, pigment that pools, and a
// ragged edge on paper. It all happens on the person's own phone or computer: the photo itself isn't sent anywhere.

const N = 480; // the painting is N by N

/** Smooth random blotches, 0 to 1, the same every time for a seed. */
function noise(seed, base, octaves) {
  let s = seed * 7919 + 17;
  const rnd = () => { s = (s * 1664525 + 1013904223) >>> 0; return s / 4294967296; };
  const out = new Float32Array(N * N);
  let amp = 1, lo = 9, hi = -9;
  for (let o = 0; o < octaves; o++, amp /= 2) {
    const n = base * 2 ** o, w = n + 2, g = Float32Array.from({ length: w * w }, rnd);
    for (let y = 0; y < N; y++) {
      const v = (y / N) * n, j = v | 0, b = (v - j) ** 2 * (3 - 2 * (v - j));
      for (let x = 0; x < N; x++) {
        const u = (x / N) * n, i = u | 0, a = (u - i) ** 2 * (3 - 2 * (u - i)), k = j * w + i;
        out[y * N + x] += amp * ((g[k] * (1 - a) + g[k + 1] * a) * (1 - b) + (g[k + w] * (1 - a) + g[k + w + 1] * a) * b);
      }
    }
  }
  for (const v of out) { if (v < lo) lo = v; if (v > hi) hi = v; }
  return out.map((v) => (v - lo) / (hi - lo));
}

function blur(src, sigma) {
  const r = Math.ceil(sigma * 2.6), k = Array.from({ length: r + 1 }, (_, i) => Math.exp(-(i * i) / (2 * sigma * sigma)));
  const sum = k[0] + 2 * k.slice(1).reduce((a, b) => a + b, 0);
  const pass = (a, dx, dy) => {
    const out = new Float32Array(N * N);
    for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
      let v = 0;
      for (let i = -r; i <= r; i++) v += k[Math.abs(i)] * a[Math.min(N - 1, Math.max(0, y + i * dy)) * N + Math.min(N - 1, Math.max(0, x + i * dx))];
      out[y * N + x] = v / sum;
    }
    return out;
  };
  return pass(pass(src, 1, 0), 0, 1);
}

/** Each spot takes the average of whichever corner around it is calmest: flat patches of paint with crisp edges (Kuwahara). */
function patches(ch, r) {
  const W = N + 1, L = new Float64Array(W * W), Q = new Float64Array(W * W), S = ch.map(() => new Float64Array(W * W));
  const lum = (i) => 0.3 * ch[0][i] + 0.59 * ch[1][i] + 0.11 * ch[2][i];
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    const i = y * N + x, k = (y + 1) * W + x + 1, l = lum(i);
    const add = (T, v) => { T[k] = v + T[k - 1] + T[k - W] - T[k - W - 1]; };
    add(L, l); add(Q, l * l); S.forEach((T, c) => add(T, ch[c][i]));
  }
  const out = ch.map(() => new Float32Array(N * N));
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    const sum = [0, 0, 0];
    let total = 0;
    for (const [dx, dy] of [[-r, -r], [0, -r], [-r, 0], [0, 0]]) {
      const x0 = Math.max(0, x + dx), y0 = Math.max(0, y + dy), x1 = Math.min(N, x + dx + r + 1), y1 = Math.min(N, y + dy + r + 1);
      const a = y1 * W + x1, b = y0 * W + x1, c = y1 * W + x0, d = y0 * W + x0, n = (x1 - x0) * (y1 - y0);
      const at = (T) => (T[a] - T[b] - T[c] + T[d]) / n, m = at(L), w = 1 / (1e-5 + Math.max(0, at(Q) - m * m)) ** 3;
      total += w;
      for (let q = 0; q < 3; q++) sum[q] += w * at(S[q]);
    }
    for (let q = 0; q < 3; q++) out[q][y * N + x] = sum[q] / total;
  }
  return out;
}

const clamp = (v, a = 0, b = 1) => (v < a ? a : v > b ? b : v);

/** Paints the square of `img` at crop {x, y, side} (in its own pixels) onto `canvas`. */
export function paintPhoto(canvas, img, crop) {
  canvas.width = canvas.height = N;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, N, N);
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(img, crop.x, crop.y, crop.side, crop.side, 0, 0, N, N);
  const data = ctx.getImageData(0, 0, N, N), d = data.data, n = N * N;
  let ch = [0, 1, 2].map((c) => { const a = new Float32Array(n); for (let i = 0; i < n; i++) a[i] = d[i * 4 + c] / 255; return a; });
  const grey = (c) => c[0].map((_, i) => 0.3 * c[0][i] + 0.59 * c[1][i] + 0.11 * c[2][i]);

  // Even out the light, so a dark pub photo still paints.
  const sorted = grey(ch).sort(), lo = sorted[(n * 0.01) | 0], hi = Math.max(lo + 0.15, sorted[(n * 0.99) | 0]);
  const mid = clamp((sorted[n >> 1] - lo) / (hi - lo), 0.08, 0.9), gamma = clamp(Math.log(0.56) / Math.log(mid), 0.5, 1.15);
  ch = ch.map((a) => a.map((v) => clamp((v - lo) / (hi - lo)) ** gamma));

  // Ink first, from the detailed picture: a line wherever it's darker than what's around it.
  const g = blur(grey(ch), 0.9), a1 = blur(g, 1.1), a2 = blur(g, 2.4);
  const ink = blur(a1.map((v, i) => { const t = v - 0.975 * a2[i]; return t > 0 ? 0 : Math.tanh(-t * 20); }), 0.6);

  // Then the washes.
  ch = patches(patches(ch, 5), 3);
  const L = blur(grey(ch), 1.2), blotch = noise(3, 5, 5), grain = noise(9, 150, 2), edge = noise(5, 5, 5), fine = noise(7, 34, 3);
  const PAPER = [0.985, 0.955, 0.9], INK = [0.2, 0.15, 0.13];
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    const i = y * N + x;
    const out = Math.hypot(x - N / 2, y - N / 2) / (N / 2); // 0 in the middle, 1 at the rim of the round picture
    const gx = L[i + (x < N - 1 ? 1 : 0)] - L[i - (x ? 1 : 0)], gy = L[i + (y < N - 1 ? N : 0)] - L[i - (y ? N : 0)];
    const pool = Math.min(0.45, Math.hypot(gx, gy) * 3.2);
    const wash = (0.93 - out) + (edge[i] - 0.5) * 0.3 + (fine[i] - 0.5) * 0.06; // above 0 is painted
    const on = clamp(wash / 0.035), rim = Math.exp(-(((wash - 0.03) / 0.022) ** 2)) * 0.35;
    const dens = 0.86 + pool + 0.5 * (blotch[i] - 0.5) + 0.14 * (grain[i] - 0.5) + rim;
    const pale = 0.3 * clamp((out - 0.55) / 0.4); // looser towards the edge
    const m = 0.3 * ch[0][i] + 0.59 * ch[1][i] + 0.11 * ch[2][i], k = ink[i] * clamp(wash / 0.1) * 0.8, tooth = 1 + 0.035 * (grain[i] - 0.5);
    for (let c = 0; c < 3; c++) {
      let v = clamp(m + (ch[c][i] - m) * 1.18, 0.05) ** dens; // a bit more colour than life
      v = 0.1 + 0.9 * v;
      v += (1 - v) * pale;
      v = PAPER[c] * tooth * (1 - on + on * v);
      d[i * 4 + c] = 255 * (v * (1 - k) + INK[c] * k);
    }
    d[i * 4 + 3] = 255;
  }
  ctx.putImageData(data, 0, 0);
}
