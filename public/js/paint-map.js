// The map behind the pins. paintedMap() draws it sharp from map data (js/map-style.js); where a browser can't do that,
// it falls back to the older way below.
// The older way takes OpenStreetMap's ordinary tiles and repaints each one in the browser in the
// postcards' colours: soft washes for water, parks, roads and buildings, with the street names kept in ink.
// Tiles are still fetched one at a time as people look at them. If a tile can't be repainted it shows as it is.
import { mapStyle, washes } from '/js/map-style.js';

const URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
export const OSM = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const DATA = '&copy; <a href="https://www.openmaptiles.org/">OpenMapTiles</a>';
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

/**
 * What an ordinary map colour becomes: [red, green, blue, unevenness, ink]. The nearest paints are blended, not picked,
 * because neighbouring tiles can hold slightly different versions of one colour and would otherwise show a seam.
 */
const mixed = new Map();
function mix(r, g, b) {
  const key = (r << 16) | (g << 8) | b;
  let m = mixed.get(key);
  if (m) return m;
  const sum = [0, 0, 0, 0];
  let total = 0;
  for (const [c, paint, uneven] of PAINTS) {
    // hue matters more than lightness, so a darker pink is still a motorway
    const dr = r - c[0], dg = g - c[1], db = b - c[2], l = (dr + dg + db) / 3;
    const w = 1 / ((dr - l) ** 2 + (dg - l) ** 2 + (db - l) ** 2 + 0.5 * l * l + 6) ** 2;
    total += w;
    for (let k = 0; k < 3; k++) sum[k] += paint[k] * w;
    sum[3] += uneven * w;
  }
  const light = 0.3 * r + 0.59 * g + 0.11 * b;
  // place names are a pale grey or violet on the ordinary map: ink them more strongly than coloured roads
  const grey = Math.max(r, g, b) - Math.min(r, g, b) < 48;
  m = [...sum.map((v) => v / total), Math.max(0, Math.min(1, grey ? (180 - light) / 62 : (168 - light) / 105))];
  if (mixed.size > 60000) mixed.clear();
  mixed.set(key, m);
  return m;
}
let pigment;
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
const canvas = (n) => Object.assign(document.createElement('canvas'), { width: n, height: n });
let small, big;
/** Paints one 256px map tile onto ctx, whose canvas may be 1, 2 or 3 times that size for sharp phone screens. */
export function paintTile(ctx, tile) {
  pigment ||= makePigment();
  small ||= canvas(N).getContext('2d', { willReadFrequently: true });
  const size = ctx.canvas.width, sharp = size / N;
  small.drawImage(tile, 0, 0, N, N);
  const img = small.getImageData(0, 0, N, N), px = img.data;
  const wash = new Float32Array(N * N * 3), ink = new Float32Array(N * N);
  for (let i = 0; i < N * N; i++) {
    const m = mix(px[i * 4], px[i * 4 + 1], px[i * 4 + 2]), p = pigment[i] * m[3] * 1.5;
    ink[i] = m[4];
    wash[i * 3] = m[0] - p; wash[i * 3 + 1] = m[1] - p * 0.85; wash[i * 3 + 2] = m[2] - p * 0.7;
  }
  // First the washes. Lettering isn't paint, so what's round it fills in underneath.
  for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
    const i = y * N + x;
    let r = wash[i * 3], g = wash[i * 3 + 1], b = wash[i * 3 + 2];
    if (ink[i] > 0.06) {
      let w = 0.001; r *= w; g *= w; b *= w;
      for (let v = Math.max(0, y - 2); v <= Math.min(N - 1, y + 2); v++) for (let u = Math.max(0, x - 2); u <= Math.min(N - 1, x + 2); u++) {
        const k = v * N + u;
        if (ink[k] <= 0.06) { r += wash[k * 3]; g += wash[k * 3 + 1]; b += wash[k * 3 + 2]; w++; }
      }
      r /= w; g /= w; b /= w;
    }
    px[i * 4] = r; px[i * 4 + 1] = g; px[i * 4 + 2] = b; px[i * 4 + 3] = 255;
  }
  small.putImageData(img, 0, 0);
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(small.canvas, 0, 0, size, size);
  // Then the ink, enlarged on its own and given a firm edge again, so names and lines stay crisp.
  for (let i = 0; i < N * N; i++) { px[i * 4] = px[i * 4 + 1] = px[i * 4 + 2] = ink[i] * 255; }
  small.putImageData(img, 0, 0);
  if (!big || big.canvas.width !== size) big = canvas(size).getContext('2d', { willReadFrequently: true });
  big.imageSmoothingQuality = 'high';
  big.drawImage(small.canvas, 0, 0, size, size);
  const lines = big.getImageData(0, 0, size, size), d = lines.data;
  const firm = [0, 1, 1.9, 2.6][sharp] || 1, from = sharp > 1 ? 0.2 : 0;
  for (let i = 0; i < d.length; i += 4) {
    const a = Math.min(1, Math.max(0, (d[i] / 255 - from) * firm));
    d[i] = INK[0]; d[i + 1] = INK[1]; d[i + 2] = INK[2]; d[i + 3] = a * 235;
  }
  big.putImageData(lines, 0, 0);
  ctx.drawImage(big.canvas, 0, 0);
}

/** The older way, from ready-made pictures: for phones and browsers that can't draw the sharp map. */
function pictureMap(options = {}) {
  const Painted = L.GridLayer.extend({
    createTile(at, done) {
      const sharp = Math.min(3, Math.max(1, Math.ceil((window.devicePixelRatio || 1) - 0.25)));
      const tile = canvas(N * sharp);
      const pic = new Image();
      pic.crossOrigin = 'anonymous';
      pic.onload = () => {
        const ctx = tile.getContext('2d');
        // if this browser won't let us repaint it, leave the ordinary tile
        try { paintTile(ctx, pic); } catch { ctx.drawImage(pic, 0, 0, tile.width, tile.height); }
        done(null, tile);
      };
      pic.onerror = () => {
        // Not allowed to read this tile, or it didn't arrive: try once more as a plain picture, unpainted.
        const plain = new Image();
        plain.onload = () => { tile.getContext('2d').drawImage(plain, 0, 0, tile.width, tile.height); done(null, tile); };
        plain.onerror = () => done(new Error('The map tile did not load'), tile);
        plain.src = pic.src;
      };
      pic.src = L.Util.template(URL, { x: at.x, y: at.y, z: at.z });
      return tile;
    },
  });
  return new Painted({ maxZoom: 19, attribution: OSM, ...options });
}

let engine;
/** Loads the map drawer the first time it's needed. Its worker is our own file, so the site's security rules stay tight. */
function loadEngine() {
  const script = (src) => new Promise((ok, no) => document.head.append(Object.assign(document.createElement('script'), { src, onload: ok, onerror: () => no(new Error(src)) })));
  return engine ||= (async () => {
    const gl = document.createElement('canvas').getContext('webgl2');
    if (!gl) throw new Error('This browser has no WebGL');
    gl.getExtension('WEBGL_lose_context')?.loseContext();
    await script('/vendor/maplibre/maplibre-gl-csp.js');
    window.maplibregl.setWorkerUrl('/vendor/maplibre/maplibre-gl-csp-worker.js');
    await script('/vendor/maplibre/leaflet-maplibre-gl.js');
  })();
}

/** The map's background layer, for any Leaflet map: paintedMap({ attribution }).addTo(map) */
export function paintedMap(options = {}) {
  const credit = options.attribution || OSM;
  const group = L.layerGroup();
  let sharp, settled = false;
  const fallBack = (why) => {
    if (settled) return;
    settled = true;
    console.warn('Showing the older map:', why?.message || why);
    if (sharp) group.removeLayer(sharp);
    group.addLayer(pictureMap(options));
  };
  group.once('add', () => { group._map.options.maxZoom ??= 19; }); // the pin clusters need to know how far in it goes
  group.once('add', () => loadEngine().then(() => {
    sharp = L.maplibreGL({ style: mapStyle(), attributionControl: { customAttribution: `${DATA} ${credit.replace(' contributors', '').replace('pubs also from ', '')}` }, fadeDuration: 150, pixelRatio: Math.min(3, window.devicePixelRatio || 1) });
    group.addLayer(sharp);
    const gl = sharp.getMaplibreMap();
    gl.on('style.load', () => { for (const [name, pic] of Object.entries(washes())) if (!gl.hasImage(name)) gl.addImage(name, pic, { pixelRatio: 1 }); });
    // If the map data hasn't come at all, don't leave people with a blank map.
    const wait = setTimeout(() => fallBack('the map data took too long'), 12000);
    gl.on('sourcedata', (e) => { if (e.tile) { settled = true; clearTimeout(wait); } });
    gl.on('error', (e) => { if (!settled && /planet/.test(e.error?.url || '')) { clearTimeout(wait); fallBack(e.error); } });
  }).catch(fallBack));
  group.on('remove', () => { settled = true; });
  return group;
}
