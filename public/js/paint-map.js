// The street map, painted. Takes OpenStreetMap's ordinary tiles and repaints each one in the browser in the
// postcards' colours: soft washes for water, parks, roads and buildings, with the street names kept in ink.
// Tiles are still fetched one at a time as people look at them. If a tile can't be repainted it shows as it is.
const URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
export const OSM = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const N = 256;
const INK = [58, 48, 42];

// [colour on the ordinary map, colour of paint, how unevenly the paint sits]
const PAINTS = [
  ['f2efe9', 'f8f0dc', 5], ['ffffff', 'fffaec', 3], ['e0dfdf', 'f2e6cf', 6], ['f2dad9', 'f3dfc8', 6], ['ebdbe8', 'eadfe0', 8], // land, white roads, built-up areas
  ['eeeeee', 'f4ead6', 5], ['dddde8', 'ece4d8', 5],
  ['aad3df', '96bfd8', 22], // water
  ['c8facc', 'b5cf97', 18], ['cdebb0', 'bdd29a', 18], ['add19e', '97b97c', 22], ['def6c0', 'c9d9a5', 16], ['aae0cb', 'a5c9a8', 16], ['eef0d5', 'e2dfb4', 12], ['c8d7ab', 'b9c891', 16], // green places
  ['d9d0c9', 'dfb897', 14], ['c4b6ab', 'cf9f7c', 14], // buildings
  ['f7fabf', 'f5dd94', 12], ['fcd6a4', 'f0bf78', 14], ['f9b29c', 'e8ab84', 14], ['e892a2', 'dc947a', 14], // bigger roads
  ['fff1ba', 'f5e3b0', 10], ['f5e9c6', 'f0dfae', 10],
].map(([a, b, v]) => [rgb(a), rgb(b), v]);
function rgb(h) { return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)); }

// Looked up once for every colour (5 bits each of red, green and blue): which paint, and how much ink.
let paintOf, inkOf, pigment;
function prepare() {
  paintOf = new Uint8Array(32768);
  inkOf = new Uint8Array(32768);
  for (let i = 0; i < 32768; i++) {
    const r = ((i >> 10) & 31) * 8.226, g = ((i >> 5) & 31) * 8.226, b = (i & 31) * 8.226;
    let best = Infinity;
    PAINTS.forEach(([c], k) => {
      // hue matters more than lightness, so a darker pink is still a motorway
      const dr = r - c[0], dg = g - c[1], db = b - c[2], l = (dr + dg + db) / 3;
      const d = (dr - l) ** 2 + (dg - l) ** 2 + (db - l) ** 2 + 0.5 * l * l;
      if (d < best) { best = d; paintOf[i] = k; }
    });
    const light = 0.3 * r + 0.59 * g + 0.11 * b;
    // place names are a pale grey or violet on the ordinary map: ink them more strongly than coloured roads
    const grey = Math.max(r, g, b) - Math.min(r, g, b) < 48;
    inkOf[i] = Math.max(0, Math.min(1, grey ? (180 - light) / 62 : (168 - light) / 105)) * 255;
  }
  pigment = makePigment();
}
/** Cloudy noise that repeats every tile, so washes carry on smoothly from one tile to the next. */
function makePigment() {
  let seed = 90;
  const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647) * 2 - 1;
  const out = new Float32Array(N * N);
  for (const [cells, amp] of [[4, 0.5], [9, 0.34], [32, 0.2], [128, 0.2]]) {
    const grid = Float32Array.from({ length: cells * cells }, rand);
    for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
      const gx = (x / N) * cells, gy = (y / N) * cells, x0 = gx | 0, y0 = gy | 0;
      const ease = (t) => t * t * (3 - 2 * t), fx = ease(gx - x0), fy = ease(gy - y0), x1 = (x0 + 1) % cells, y1 = (y0 + 1) % cells;
      out[y * N + x] += amp * ((grid[y0 * cells + x0] * (1 - fx) + grid[y0 * cells + x1] * fx) * (1 - fy) + (grid[y1 * cells + x0] * (1 - fx) + grid[y1 * cells + x1] * fx) * fy);
    }
  }
  return out;
}
/** Averages each pixel with its neighbours, skipping the ones with no paint (weight 0). */
function blur(src, weight, r) {
  const tmp = new Float32Array(N * N * 4), out = new Float32Array(N * N * 3);
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    let a = 0, b = 0, c = 0, w = 0;
    for (let d = Math.max(0, x - r), e = Math.min(N - 1, x + r); d <= e; d++) { const i = y * N + d, k = weight[i]; a += src[i * 3] * k; b += src[i * 3 + 1] * k; c += src[i * 3 + 2] * k; w += k; }
    const o = (y * N + x) * 4; tmp[o] = a; tmp[o + 1] = b; tmp[o + 2] = c; tmp[o + 3] = w;
  }
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    let a = 0, b = 0, c = 0, w = 0;
    for (let d = Math.max(0, y - r), e = Math.min(N - 1, y + r); d <= e; d++) { const i = (d * N + x) * 4; a += tmp[i]; b += tmp[i + 1]; c += tmp[i + 2]; w += tmp[i + 3]; }
    const o = (y * N + x) * 3, k = w || 1; out[o] = a / k; out[o + 1] = b / k; out[o + 2] = c / k;
  }
  return out;
}
export function paintTile(ctx) {
  if (!paintOf) prepare();
  const img = ctx.getImageData(0, 0, N, N), px = img.data;
  const wash = new Float32Array(N * N * 3), weight = new Float32Array(N * N), ink = new Uint8Array(N * N);
  for (let i = 0; i < N * N; i++) {
    const k = ((px[i * 4] >> 3) << 10) | ((px[i * 4 + 1] >> 3) << 5) | (px[i * 4 + 2] >> 3);
    const [, c, uneven] = PAINTS[paintOf[k]];
    const p = pigment[i] * uneven * 1.5;
    ink[i] = inkOf[k];
    weight[i] = ink[i] > 25 ? 0.002 : 1; // lettering isn't paint: what's round it fills in underneath
    wash[i * 3] = c[0] - p; wash[i * 3 + 1] = c[1] - p * 0.85; wash[i * 3 + 2] = c[2] - p * 0.7;
  }
  const soft = blur(wash, weight, 1), wide = blur(soft, new Float32Array(N * N).fill(1), 4);
  for (let i = 0; i < N * N; i++) {
    const a = (ink[i] / 255) * 0.88;
    for (let c = 0; c < 3; c++) {
      const v = soft[i * 3 + c];
      // paint gathers and darkens where a wash stops
      const edge = Math.min(0, v - wide[i * 3 + c]) * 0.55;
      px[i * 4 + c] = (v + edge) * (1 - a) + (INK[c] * 0.72 + px[i * 4 + c] * 0.28) * a;
    }
    px[i * 4 + 3] = 255;
  }
  ctx.putImageData(img, 0, 0);
}

/** The map's background layer, for any Leaflet map: paintedMap({ attribution }).addTo(map) */
export function paintedMap(options = {}) {
  const Painted = L.GridLayer.extend({
    createTile(at, done) {
      const tile = document.createElement('canvas');
      tile.width = tile.height = N;
      const pic = new Image();
      pic.crossOrigin = 'anonymous';
      pic.onload = () => {
        const ctx = tile.getContext('2d', { willReadFrequently: true });
        ctx.drawImage(pic, 0, 0, N, N);
        try { paintTile(ctx); } catch { /* this browser won't let us repaint it: leave the ordinary tile */ }
        done(null, tile);
      };
      pic.onerror = () => {
        // Not allowed to read this tile, or it didn't arrive: try once more as a plain picture, unpainted.
        const plain = new Image();
        plain.onload = () => { tile.getContext('2d').drawImage(plain, 0, 0, N, N); done(null, tile); };
        plain.onerror = () => done(new Error('The map tile did not load'), tile);
        plain.src = pic.src;
      };
      pic.src = L.Util.template(URL, { x: at.x, y: at.y, z: at.z });
      return tile;
    },
  });
  return new Painted({ maxZoom: 19, attribution: OSM, ...options });
}
