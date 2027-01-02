// How the map is drawn: the postcards' colours, with firm ink edges and names. Drawn by MapLibre from OpenFreeMap's
// map data (OpenStreetMap, free and no key), so it's as sharp as the screen at any size.
const INK = '#2b2520', PAPER = '#fbf3df', HALO = '#fffaf0';
const SEA = '#6fb1d6', SHORE = '#1f5d7f', WOOD = '#8fbf6f', GRASS = '#bcd989', PARK = '#a5d07c';
const SRC = 'openmaptiles';
// English (or the Latin spelling) first, since the site is in English
const NAME = ['coalesce', ['get', 'name:en'], ['get', 'name:latin'], ['get', 'name']];
const by = (...stops) => ['interpolate', ['exponential', 1.5], ['zoom'], ...stops];
const even = (...stops) => ['interpolate', ['linear'], ['zoom'], ...stops];
const is = (key, ...v) => ['match', ['get', key], v, true, false];

const fill = (id, layer, color, filter, more = {}) => ({ id, type: 'fill', source: SRC, 'source-layer': layer, ...(filter && { filter }), paint: { 'fill-color': color, ...more } });
const wash = (id, layer, pattern, opacity, filter) => ({ id, type: 'fill', source: SRC, 'source-layer': layer, ...(filter && { filter }), paint: { 'fill-pattern': pattern, 'fill-opacity': opacity } });
const line = (id, layer, color, width, filter, more = {}, minzoom = 0) => ({
  id, type: 'line', source: SRC, 'source-layer': layer, minzoom, filter: filter || true, layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': color, 'line-width': width, ...more },
});
const text = (id, layer, filter, size, { font = 'Bold', color = INK, minzoom = 0, maxzoom = 24, layout = {}, halo = 1.8 } = {}) => ({
  id, type: 'symbol', source: SRC, 'source-layer': layer, minzoom, maxzoom, filter,
  layout: { 'text-field': NAME, 'text-font': [`Noto Sans ${font}`], 'text-size': size, 'text-max-width': 8, 'text-padding': 4, ...layout },
  paint: { 'text-color': color, 'text-halo-color': HALO, 'text-halo-width': halo },
});

// Each kind of road: an ink edge first, then the paint on top. [name, classes, colour, edge, widths, from zoom]
const ROADS = [
  ['lane', ['service', 'track'], '#fffdf6', '#c9b99a', by(14, 0.8, 16, 3, 19, 11), 14],
  ['street', ['minor'], '#fffdf6', '#b9a687', by(12.5, 0.6, 14, 2.6, 16, 7, 19, 24), 12.5],
  ['tertiary', ['tertiary', 'secondary'], '#ffe08a', '#b98a2e', by(9, 0.5, 12, 1.8, 14, 4.5, 16, 10, 19, 30), 9],
  ['primary', ['primary', 'trunk'], '#f9b64e', '#a86a1c', by(6, 0.5, 9, 1.5, 12, 3, 14, 6, 16, 13, 19, 34), 6],
  ['motorway', ['motorway'], '#e8744f', '#8f3620', by(5, 0.7, 9, 2, 12, 3.6, 14, 7, 16, 14, 19, 36), 5],
];
const wider = (w, by2) => w.map((v, i) => (i > 3 && i % 2 === 0 ? v + by2 : v)); // the widths in a stops list, a bit more
const bare = ['!=', ['get', 'brunnel'], 'tunnel'];

export function mapStyle() {
  const land = ['!=', ['get', 'maritime'], 1];
  return {
    version: 8,
    glyphs: 'https://tiles.openfreemap.org/fonts/{fontstack}/{range}.pbf',
    sources: { [SRC]: { type: 'vector', url: 'https://tiles.openfreemap.org/planet' } },
    layers: [
      { id: 'paper', type: 'background', paint: { 'background-color': PAPER } },
      fill('built-up', 'landuse', '#f3e3c6', is('class', 'residential', 'suburb', 'neighbourhood', 'commercial', 'retail', 'industrial'), { 'fill-opacity': even(5, 0.9, 13, 0.6) }),
      fill('grass', 'landcover', GRASS, is('class', 'grass', 'wetland'), { 'fill-opacity': 0.8 }),
      fill('sand', 'landcover', '#f6dd9b', is('class', 'sand')),
      fill('wood', 'landcover', WOOD, is('class', 'wood'), { 'fill-opacity': 0.85 }),
      fill('ice', 'landcover', '#f4f9fb', is('class', 'ice')),
      fill('pitch', 'landuse', PARK, is('class', 'pitch', 'track', 'cemetery', 'playground', 'stadium')),
      fill('national-park', 'park', PARK, null, { 'fill-opacity': 0.28 }),
      wash('wood-wash', 'landcover', 'wash-dark', 0.5, is('class', 'wood', 'grass')),
      fill('water', 'water', SEA, bare),
      wash('water-wash', 'water', 'wash-sea', 0.4, bare),
      line('shore', 'water', SHORE, even(4, 0.7, 10, 1.1, 16, 1.8), bare),
      line('river', 'waterway', '#4d9bc6', by(8, 0.6, 12, 1.6, 16, 5), ['all', bare, is('class', 'river', 'canal')]),
      line('stream', 'waterway', '#6fb1d6', by(12, 0.5, 17, 2.5), ['all', bare, is('class', 'stream', 'drain', 'ditch')], {}, 12),
      fill('runway', 'aeroway', '#e6dcc6'),
      { ...fill('building', 'building', '#efcfae', null, { 'fill-outline-color': '#a8714f', 'fill-opacity': even(13.5, 0, 14.5, 1) }), minzoom: 13.5 },
      line('rail', 'transportation', '#6d5f52', by(10, 0.5, 14, 1.4, 18, 3), ['all', bare, is('class', 'rail')], { 'line-dasharray': [3, 1.6] }, 10),
      line('path', 'transportation', '#a5764f', by(14, 0.8, 18, 2.4), ['all', bare, is('class', 'path', 'pedestrian')], { 'line-dasharray': [1.5, 1.8] }, 14),
      ...ROADS.map(([id, cls, , edge, w, z]) => line(`${id}-edge`, 'transportation', edge, wider(w, id === 'lane' ? 1 : 1.6), ['all', bare, is('class', ...cls)], {}, Math.max(z, 8))),
      ...ROADS.map(([id, cls, color, , w, z]) => line(id, 'transportation', color, w, ['all', bare, is('class', ...cls)], {}, z)),
      line('county', 'boundary', '#8a6fa0', even(5, 0.6, 12, 1.6), ['all', land, ['>=', ['get', 'admin_level'], 4], ['<=', ['get', 'admin_level'], 6]], { 'line-dasharray': [3, 2], 'line-opacity': 0.7 }, 5),
      line('country', 'boundary', '#5e3f7d', even(2, 0.8, 10, 2.4), ['all', land, ['==', ['get', 'admin_level'], 2]], { 'line-dasharray': [5, 2] }),

      text('street-name', 'transportation_name', is('class', 'minor', 'service', 'track', 'path', 'pedestrian'), even(14, 11.5, 18, 15), { minzoom: 14, font: 'Regular', layout: { 'symbol-placement': 'line' } }),
      text('road-name', 'transportation_name', is('class', 'motorway', 'trunk', 'primary', 'secondary', 'tertiary'), even(12, 11.5, 18, 16), { minzoom: 12.5, layout: { 'symbol-placement': 'line' } }),
      text('water-name', 'water_name', ['!', is('class', 'ocean')], even(6, 12, 14, 15), { font: 'Italic', color: '#14486a', halo: 1.2 }),
      text('ocean-name', 'water_name', is('class', 'ocean'), 15, { font: 'Italic', color: '#14486a', halo: 1.2 }),
      text('place-small', 'place', is('class', 'suburb', 'quarter', 'neighbourhood', 'hamlet'), even(11, 11.5, 16, 15), { minzoom: 12, color: '#5b4a3c' }),
      text('village', 'place', is('class', 'village'), even(9, 11, 14, 16), { minzoom: 10 }),
      text('town', 'place', is('class', 'town'), even(7, 12, 13, 19), { minzoom: 7.5 }),
      text('region', 'place', is('class', 'state'), even(5, 11, 8, 14), { minzoom: 5, maxzoom: 8, color: '#5e3f7d', layout: { 'text-transform': 'uppercase', 'text-letter-spacing': 0.12 } }),
      text('city', 'place', is('class', 'city'), even(4, 12, 8, 16, 12, 24), { maxzoom: 15, layout: { 'symbol-sort-key': ['get', 'rank'] }, halo: 2.2 }),
      text('country-name', 'place', is('class', 'country'), even(2, 12, 6, 18), { maxzoom: 7, color: '#0b3d2e', layout: { 'text-transform': 'uppercase', 'text-letter-spacing': 0.1 }, halo: 2.2 }),
    ],
  };
}

/** Cloudy paint to lay over the flat colours: soft blotches that repeat without a seam. Returns { wash-sea, wash-dark } as pictures. */
export function washes() {
  const N = 512;
  const paint = (seed, [r, g, b], strength) => {
    const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647);
    const sum = new Float32Array(N * N);
    for (const [cells, amp] of [[5, 0.36], [11, 0.3], [27, 0.2], [90, 0.14]]) {
      const grid = Float32Array.from({ length: cells * cells }, rand);
      for (let y = 0; y < N; y++) for (let x = 0; x < N; x++) {
        const gx = (x / N) * cells, gy = (y / N) * cells, x0 = gx | 0, y0 = gy | 0, x1 = (x0 + 1) % cells, y1 = (y0 + 1) % cells;
        const ease = (t) => t * t * (3 - 2 * t), fx = ease(gx - x0), fy = ease(gy - y0);
        sum[y * N + x] += amp * ((grid[y0 * cells + x0] * (1 - fx) + grid[y0 * cells + x1] * fx) * (1 - fy) + (grid[y1 * cells + x0] * (1 - fx) + grid[y1 * cells + x1] * fx) * fy);
      }
    }
    const data = new Uint8ClampedArray(N * N * 4);
    sum.forEach((v, i) => { const a = Math.max(0, Math.min(1, (v - 0.3) * 2.2)) * strength; data.set([r * a, g * a, b * a, a * 255], i * 4); });
    return { width: N, height: N, data };
  };
  return { 'wash-sea': paint(90, [38, 104, 158], 0.5), 'wash-dark': paint(7, [66, 120, 52], 0.55) };
}
