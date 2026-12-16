// Shared by every page: the API helper, the header's sign-in state and the mobile menu.
export async function api(path, { method = 'GET', body } = {}) {
  const res = await fetch('/api/' + path, {
    method,
    credentials: 'same-origin',
    headers: body !== undefined || method !== 'GET' ? { 'Content-Type': 'application/json', 'X-Craic': '1' } : {},
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });
  let data = {};
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok) {
    const err = new Error(data.error || (res.status >= 500 ? 'The server had a problem. Try again in a minute.' : 'Something went wrong.'));
    err.status = res.status;
    throw err;
  }
  return data;
}

let mePromise = null;
export function me() {
  if (!mePromise) mePromise = api('me').then((d) => d.user).catch(() => null);
  return mePromise;
}

export const AREAS = [
  ['manchester', 'Greater Manchester'],
  ['antrim', 'Co. Antrim'],
  ['ireland', 'Elsewhere in Ireland'],
  ['uk', 'Elsewhere in the UK'],
  ['world', 'Elsewhere in the world'],
];
export const areaLabel = (k) => (AREAS.find((a) => a[0] === k) || [])[1] || '';

export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

export function showMsg(el, text, ok = false) {
  el.textContent = text;
  el.className = 'msg ' + (ok ? 'ok' : 'err');
  el.classList.toggle('hidden', !text);
}

// header: the same menu on every page, the menu button for phones, and "Sign in" / name.
// Pages written with a short menu get the full one here; the admin page has its own (data-nav="admin").
const NAV = [['/#apps', 'Apps'], ['/track/', 'Craic Track'], ['/craic-gaa-27/', 'Craic GAA 27'], ['/news/', 'News']];
let nav = document.querySelector('.site-head .nav');
// Pages written with no menu at all (the setup pages) get one too.
if (!nav && document.querySelector('.site-head .wrap')) {
  nav = Object.assign(document.createElement('nav'), { className: 'nav' });
  nav.innerHTML = '<a href="/account/" id="nav-auth">Account</a>';
  document.querySelector('.site-head .wrap').append(nav);
}
if (nav && !nav.dataset.nav && !nav.querySelector('a[href="/news/"]')) {
  const auth = nav.querySelector('#nav-auth');
  nav.querySelectorAll('a:not(#nav-auth)').forEach((a) => a.remove());
  for (const [href, label] of NAV) {
    const a = Object.assign(document.createElement('a'), { href, textContent: label });
    if (href !== '/#apps' && location.pathname.startsWith(href)) a.setAttribute('aria-current', 'page');
    nav.insertBefore(a, auth);
  }
  if (auth) auth.classList.add('btn');
}
let menuBtn = document.querySelector('.site-head .menu-btn');
if (nav && !menuBtn) {
  menuBtn = Object.assign(document.createElement('button'), { className: 'menu-btn', type: 'button', textContent: '☰' });
  menuBtn.setAttribute('aria-label', 'Menu');
  menuBtn.setAttribute('aria-expanded', 'false');
  nav.before(menuBtn);
}
const closeMenu = () => { nav?.classList.remove('open'); menuBtn?.setAttribute('aria-expanded', 'false'); };
menuBtn?.addEventListener('click', (e) => {
  e.stopPropagation();
  const open = nav.classList.toggle('open');
  menuBtn.setAttribute('aria-expanded', String(open));
});
document.addEventListener('click', (e) => { if (nav?.classList.contains('open') && !nav.contains(e.target)) closeMenu(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && nav?.classList.contains('open')) { closeMenu(); menuBtn.focus(); } });

/** A round avatar: the profile picture, or the person's initials. */
export function avatarHtml(u, cls = '') {
  if (u && u.avatar) return `<img class="avatar ${cls}" src="${esc(u.avatar)}" alt="">`;
  const initials = String(u?.name || '?').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
  return `<span class="avatar ${cls}" aria-hidden="true">${esc(initials)}</span>`;
}

const authLink = document.getElementById('nav-auth');
if (authLink) {
  me().then((u) => {
    if (u) {
      authLink.classList.add('who');
      authLink.innerHTML = `${avatarHtml(u)}<span>${esc(u.name.split(' ')[0])}</span>`;
      authLink.href = '/account/';
      authLink.setAttribute('aria-label', 'Your profile');
    }
  });
}

// The footer: the same on every page, written here so it only needs changing in one place.
const foot = document.querySelector('footer.site-foot');
if (foot && !foot.dataset.keep) {
  const col = (title, links) => `<div class="foot-col"><h3>${title}</h3><ul>${links.map(([h, l]) => `<li><a href="${h}">${l}</a></li>`).join('')}</ul></div>`;
  const adult = foot.textContent.includes('18+'); // Craic GAA 27's footer says it's 18+ only
  foot.classList.add('mega');
  foot.innerHTML = `
    <div class="foot-glow" aria-hidden="true"></div>
    <div class="wrap foot-top">
      <div class="foot-brand">
        <a class="brand" href="/"><svg class="logo" aria-hidden="true"><use href="/img/icons.svg#logo"/></svg><span>craic<span class="dot">.</span>online</span></a>
        <p>Irish pubs, live music and the craic, wherever you are in the world.</p>
        <p class="foot-live"><span class="pulse" aria-hidden="true"></span>8,000+ Irish pubs in 99 countries, rated by the people who drink in them</p>
        <a class="btn foot-cta" href="/track/">Open Craic Track</a>
      </div>
      ${col('Craic Track', [['/track/', 'Find a pub'], ['/track/#gigs', 'What\'s on'], ['/prices/', 'Pint price league'], ['/crawl/', 'Plan a pub crawl'], ['/passport/', 'Pub passport'], ['/friends/', 'Friends']])}
      ${col('For pubs', [['/for-pubs/', 'Get your pub online'], ['/account/', 'Claim your pub'], ['/my-pub/', 'Your pub\'s dashboard'], ['/for-pubs/#interested', 'Talk to us']])}
      ${col('Craic Online', [['/news/', 'News'], ['/#apps', 'Our apps'], ['/craic-gaa-27/', 'Craic GAA 27'], ['mailto:support@craic.online', 'support@craic.online']])}
    </div>
    <div class="wrap foot-bottom">
      <span>&copy; ${new Date().getFullYear()} Craic Online${adult ? ' · 18+ only' : ''}</span>
      <span class="foot-legal"><a href="/privacy/">Privacy</a><a href="/privacy/#payments">Payments</a><a href="/account/">Your account</a></span>
      <button type="button" class="foot-up" aria-label="Back to the top">Top</button>
    </div>`;
  foot.querySelector('.foot-up').addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
}
const year = document.getElementById('year');
if (year) year.textContent = new Date().getFullYear();

// Counts this page view for Admin -> Analytics: no cookies, nothing stored on your device, nothing sent
// anywhere but our own server. Not sent at all if your browser asks sites not to track you.
(function countView() {
  try {
    if (navigator.globalPrivacyControl || navigator.doNotTrack === '1' || window.doNotTrack === '1') return;
    if (/^\/(admin|setup-|api)/.test(location.pathname) || navigator.webdriver) return;
    const src = new URLSearchParams(location.search).get('utm_source') || '';
    fetch('/api/hit', {
      method: 'POST', keepalive: true, credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Craic': '1' },
      body: JSON.stringify({ p: location.pathname, r: document.referrer, s: src, w: window.innerWidth, tz: Intl.DateTimeFormat().resolvedOptions().timeZone || '' }),
    }).catch(() => {});
  } catch { /* counting must never break a page */ }
})();

// Pages made on Admin -> Pages that are set to show in the menu or the footer.
(async function addPageLinks() {
  try {
    const r = await fetch('/api/site-links', { credentials: 'same-origin' });
    if (!r.ok) return;
    const d = await r.json();
    const link = (p) => {
      const a = document.createElement('a');
      a.href = String(p.url).startsWith('/') ? p.url : '/';
      a.textContent = p.title;
      if (location.pathname === a.getAttribute('href')) a.setAttribute('aria-current', 'page');
      return a;
    };
    const navEl = document.querySelector('.site-head .nav:not([data-nav])');
    const auth = navEl?.querySelector('#nav-auth');
    if (navEl) for (const p of d.menu || []) navEl.insertBefore(link(p), auth || null);
    const footCol = [...document.querySelectorAll('.site-foot.mega .foot-col')].find((c) => c.querySelector('h3')?.textContent === 'Craic Online');
    const ul = footCol?.querySelector('ul');
    if (ul) for (const p of d.footer || []) { const li = document.createElement('li'); li.append(link(p)); ul.insertBefore(li, ul.lastElementChild); }
  } catch { /* links are a nice extra; the page works without them */ }
})();
