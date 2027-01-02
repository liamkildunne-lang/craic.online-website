// Craic Live: the gigs, live trad, live music, the bands and your favourites. Each has its own address; a band's is /band/{name}.
import { api, me } from '/js/common.js';
import { loadPubList } from '/js/pubs.js';
import { gigTools } from '/js/gigs.js';
import { musicPage } from '/live/music.js?v=1';

const el = document.getElementById('live');
const VIEWS = ['trad', 'music', 'bands', 'favourites'];
const state = { pubs: [], byId: new Map(), hidden: new Set(), user: null, here: null, going: null, music: null, band: null, mview: null };

// A pub opens on Craic Track; the back button returns here.
const openPub = (id) => { location.href = `/track/?pub=${encodeURIComponent(id)}`; };
const again = async () => { state.music = null; await pages.render(el); };
const tools = gigTools({ state, openPub, added: again });
const pages = musicPage({ state, ...tools, toList: () => { if (history.state?.live) history.back(); else go(null, 'bands'); } });

function readAddress() {
  const view = new URLSearchParams(location.search).get('view');
  state.band = location.pathname.match(/^\/band\/([a-z0-9-]+)/)?.[1] || null;
  state.mview = !state.band && VIEWS.includes(view) ? view : null;
}
async function show() {
  const now = state.band ? 'bands' : state.mview || '';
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
  const [{ pubs }, user, stats] = await Promise.all([loadPubList(), me(), api('pubs').catch(() => ({}))]);
  state.pubs = pubs;
  for (const p of pubs) state.byId.set(p.id, p);
  state.hidden = new Set(stats.hidden || []);
  state.user = user;
  await show();
})();
