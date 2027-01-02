// Craic Live: the gigs, music in the pubs, the artists and your favourites. Each has its own address; an artist's is /band/{name}.
import { api, me } from '/js/common.js';
import { loadPubList } from '/js/pubs.js';
import { gigTools } from '/js/gigs.js';
import { musicPage } from '/live/music.js?v=3';

const el = document.getElementById('live');
const VIEWS = ['pubs', 'artists', 'favourites'];
const OLD = { bands: ['artists'], trad: ['pubs', 'trad'], music: ['pubs', 'live'] }; // what the sections were first called
const state = { pubs: [], byId: new Map(), hidden: new Set(), user: null, here: null, going: null, music: null, band: null, mview: null, only: null, stats: {}, postcards: {} };

// A pub opens on Craic Track; the back button returns here.
const openPub = (id) => { location.href = `/track/?pub=${encodeURIComponent(id)}`; };
const again = async () => { state.music = null; await pages.render(el); };
const tools = gigTools({ state, openPub, added: again });
const pages = musicPage({ state, ...tools, toList: () => { if (history.state?.live) history.back(); else go(null, 'artists'); },
  // A pub's postcard or main photo, if it has one.
  pubPic: (p) => state.stats[p.id]?.postcard || (state.postcards[p.id] ? `/img/postcards/${state.postcards[p.id]}-small.webp` : state.stats[p.id]?.cover) });

function readAddress() {
  const asked = new URLSearchParams(location.search).get('view');
  const [view, only = null] = Object.hasOwn(OLD, asked) ? OLD[asked] : [asked];
  state.only = only;
  state.band = location.pathname.match(/^\/band\/([a-z0-9-]+)/)?.[1] || null;
  state.mview = !state.band && VIEWS.includes(view) ? view : null;
}
async function show() {
  const now = state.band ? 'artists' : state.mview || '';
  for (const a of document.querySelectorAll('.live-tabs a')) {
    if (a.dataset.mview === now) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
  }
  await pages.render(el);
}

const scrolls = new Map(); // where you were on each page
const here = () => location.pathname + location.search;
let at = here();
async function go(band, view) {
  scrolls.set(at, window.scrollY);
  history.pushState({ live: true }, '', band ? `/band/${encodeURIComponent(band)}` : `/live/${view ? `?view=${view}` : ''}`);
  at = here();
  readAddress();
  await show();
  // Back up to where the tabs are, if you'd scrolled past them.
  const head = document.querySelector('.live-head'), top = head.offsetTop + head.offsetHeight - document.querySelector('.site-head').offsetHeight;
  window.scrollTo({ top: Math.min(window.scrollY, top), behavior: 'instant' });
}
document.querySelector('main').addEventListener('click', async (e) => {
  const a = e.target.closest('[data-band], [data-mview]');
  if (a) {
    if (e.metaKey || e.ctrlKey || e.shiftKey) return; // a new tab
    e.preventDefault();
    go(a.dataset.band || null, a.dataset.mview || null);
    return;
  }
  if (await tools.regularAction(e, again)) return;
  tools.gigAction(e, again);
});
window.addEventListener('popstate', async () => {
  scrolls.set(at, window.scrollY);
  at = here();
  readAddress();
  await show();
  window.scrollTo({ top: scrolls.get(at) || 0, behavior: 'instant' });
});

(async () => {
  readAddress();
  const [{ pubs }, user, stats, postcards] = await Promise.all([loadPubList(), me(), api('pubs').catch(() => ({})), fetch('/track/postcards.json').then((r) => r.json()).catch(() => ({}))]);
  state.stats = stats.pubs || {};
  state.postcards = postcards;
  state.pubs = pubs;
  for (const p of pubs) state.byId.set(p.id, p);
  state.hidden = new Set(stats.hidden || []);
  state.user = user;
  await show();
})();
